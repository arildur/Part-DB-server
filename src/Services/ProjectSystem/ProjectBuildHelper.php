<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
namespace App\Services\ProjectSystem;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\PriceInformations\Currency;
use App\Exceptions\StockConflictException;
use App\Helpers\Projects\ProjectBuildRequest;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\Parts\PricedetailHelper;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @see \App\Tests\Services\ProjectSystem\ProjectBuildHelperTest
 */
final readonly class ProjectBuildHelper
{
    private const AMOUNT_PRECISION = 10;

    public function __construct(
        private PartLotWithdrawAddHelper $withdraw_add_helper,
        private PricedetailHelper $pricedetailHelper,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Returns the maximum buildable amount of the given BOM entry based on the stock of the used parts.
     * This function only works for BOM entries that are associated with a part.
     */
    public function getMaximumBuildableCountForBOMEntry(ProjectBOMEntry $projectBOMEntry): int
    {
        $part = $projectBOMEntry->getPart();

        if (!$part instanceof Part) {
            throw new \InvalidArgumentException('This function cannot determine the maximum buildable count for a BOM entry without a part!');
        }

        if ($projectBOMEntry->getQuantity() <= 0) {
            throw new \RuntimeException('The quantity of the BOM entry must be greater than 0!');
        }

        //Rounded first, as a float division can land just below a whole number: floor(0.3 / 0.1) is 2. Stock reserved
        //for planned builds is not available.
        return (int) floor(round($part->getAvailableAmountSum() / $projectBOMEntry->getQuantity(), self::AMOUNT_PRECISION));
    }

    /**
     * Returns the maximum buildable amount of the given project, based on the stock of the used parts in the BOM.
     */
    public function getMaximumBuildableCount(Project $project): int
    {
        $bom_entries = $project->getBomEntries();
        if ($bom_entries->isEmpty()) {
            return 0;
        }
        $maximum_buildable_count = PHP_INT_MAX;
        foreach ($bom_entries as $bom_entry) {
            //Skip BOM entries without a part (as we can not determine that)
            if (!$bom_entry->isPartBomEntry()) {
                continue;
            }
            //The maximum buildable count for the whole project is the minimum of all BOM entries
            $maximum_buildable_count = min($maximum_buildable_count, $this->getMaximumBuildableCountForBOMEntry($bom_entry));
        }

        [$reach, $stock] = $this->getCountedReach($project);
        if (!$this->hasSharedLot($reach)) {
            return $maximum_buildable_count;
        }

        //Each entry counted alone says too much when entries draw on the same stock
        $quantities = [];
        foreach ($project->getBomEntries() as $bom_entry) {
            if ($bom_entry->isPartBomEntry()) {
                $quantities[spl_object_id($bom_entry)] = ['quantity' => $bom_entry->getQuantity(), 'lots' => $reach[spl_object_id($bom_entry)]];
            }
        }

        return BomStockAllocator::maximumBuilds($quantities, $stock, $maximum_buildable_count);
    }

    /**
     * Returns the maximum buildable amount of the given project as string, based on the stock of the used parts in the BOM.
     * If the maximum buildable count is infinite, the string '∞' is returned.
     * @param  Project  $project
     * @return string
     */
    public function getMaximumBuildableCountAsString(Project $project): string
    {
        $max_count = $this->getMaximumBuildableCount($project);
        if ($max_count === PHP_INT_MAX) {
            return '∞';
        }
        return (string) $max_count;
    }

    /**
     * Checks if the given project can be built with the current stock.
     * This means that the maximum buildable count is greater or equal than the requested $number_of_projects
     * @param int $number_of_builds
     */
    public function isProjectBuildable(Project $project, int $number_of_builds = 1): bool
    {
        return $this->getMaximumBuildableCount($project) >= $number_of_builds;
    }

    /**
     * Check if the given BOM entry can be built with the current stock.
     * This means that the maximum buildable count is greater or equal than the requested $number_of_projects
     */
    public function isBOMEntryBuildable(ProjectBOMEntry $bom_entry, int $number_of_builds = 1): bool
    {
        return $this->getMaximumBuildableCountForBOMEntry($bom_entry) >= $number_of_builds;
    }

    /**
     * Returns the project BOM entries for which parts are missing in the stock for the given number of builds
     * @param  Project  $project The project for which the BOM entries should be checked
     * @param  int  $number_of_builds How often should the project be build?
     * @return ProjectBOMEntry[]
     */
    public function getNonBuildableProjectBomEntries(Project $project, int $number_of_builds = 1): array
    {
        if ($number_of_builds < 1) {
            throw new \InvalidArgumentException('The number of builds must be greater than 0!');
        }

        $short = $this->getShortAmounts($project, $number_of_builds);

        return array_values(array_filter(
            $project->getBomEntries()->toArray(),
            static fn (ProjectBOMEntry $entry): bool => isset($short[spl_object_id($entry)])
        ));
    }

    /**
     * Returns what is available to the given BOM entry for the given number of builds, after what the other entries need.
     */
    public function getAvailableAmountForBOMEntry(ProjectBOMEntry $entry, int $number_of_builds = 1): float
    {
        $needed = round($entry->getQuantity() * $number_of_builds, self::AMOUNT_PRECISION);
        $project = $entry->getProject();
        if (!$project instanceof Project) {
            throw new \InvalidArgumentException('The given BOM entry must belong to a project!');
        }

        return round($needed - ($this->getShortAmounts($project, $number_of_builds)[spl_object_id($entry)] ?? 0.0), self::AMOUNT_PRECISION);
    }

    /**
     * Returns what the part BOM entries lack for the given number of builds, by the object ID of the entry.
     * @return array<int, float>
     */
    private function getShortAmounts(Project $project, int $number_of_builds): array
    {
        [$reach, $stock] = $this->getCountedReach($project);

        $wanted = [];
        //By ID, so that a BOM that can not be covered always comes out short on the same entries
        $entries = $project->getBomEntries()->filter(static fn (ProjectBOMEntry $entry): bool => $entry->isPartBomEntry())->toArray();
        usort($entries, static fn (ProjectBOMEntry $a, ProjectBOMEntry $b): int => ($a->getID() ?? PHP_INT_MAX) <=> ($b->getID() ?? PHP_INT_MAX));
        foreach ($entries as $entry) {
            $wanted[spl_object_id($entry)] = [
                'need' => round($entry->getQuantity() * $number_of_builds, self::AMOUNT_PRECISION),
                'lots' => $reach[spl_object_id($entry)],
            ];
        }

        return BomStockAllocator::allocate($wanted, $stock)['short'];
    }

    /**
     * Returns the lots each part BOM entry can draw on as far as the stock total counts them, and the amount of each lot.
     * Expired lots are not counted, nor stock reserved for planned builds. All by object ID, as this also works on
     * entries and lots not saved yet.
     * @return array{0: array<int, list<int>>, 1: array<int, float>}
     */
    private function getCountedReach(Project $project): array
    {
        $reach = [];
        $stock = [];
        foreach ($project->getBomEntries() as $entry) {
            if (!$entry->isPartBomEntry()) {
                continue;
            }
            $reach[spl_object_id($entry)] = [];
            foreach ($entry->getLotsInReach() as $lot) {
                if ($lot->isExpired() !== true) {
                    $reach[spl_object_id($entry)][] = spl_object_id($lot);
                    $stock[spl_object_id($lot)] = $lot->getWithdrawableAmount();
                }
            }
        }

        return [$reach, $stock];
    }

    /**
     * @param  array<int, list<int>>  $reach
     */
    private function hasSharedLot(array $reach): bool
    {
        $lots = array_merge(...array_values($reach) ?: [[]]);

        return count($lots) !== count(array_unique($lots));
    }

    /**
     * Whether a lot of the given part can take the built units of the given build part: the build part itself, or for a
     * meta build part one of its connected parts (see Part::getLotsForBuiltUnits()).
     */
    private function isPartForBuiltUnits(?Part $part, ?Part $buildPart): bool
    {
        if (!$part instanceof Part || !$buildPart instanceof Part) {
            return false;
        }
        if ($part === $buildPart) {
            return true;
        }
        if (!$buildPart->getKind()->allowsConnections()) {
            return false;
        }
        foreach ($buildPart->getOrderedConnections() as $connection) {
            if ($connection->getConnectedPart() === $part) {
                return true;
            }
        }

        return false;
    }

    /**
     * Withdraw the parts from the stock using the given ProjectBuildRequest and create the build parts entries, if needed.
     * The ProjectBuildRequest has to be validated before!!
     * You have to flush changes to DB afterward
     */
    public function doBuild(ProjectBuildRequest $buildRequest): void
    {
        $message = $buildRequest->getComment();
        $message .= ' (Project build: '.$buildRequest->getProject()->getName().')';

        //One withdrawal per lot, of the sum over all entries. A rounded sum can come out just above what a lot has, so
        //at most that; a real shortage is left to the withdrawal, which refuses it.
        foreach ($buildRequest->getLotsOfBuild() as $part_lot) {
            $amount = $buildRequest->getLotWithdrawAmount($part_lot);
            if ($amount - $part_lot->getWithdrawableAmount() < 10 ** -self::AMOUNT_PRECISION) {
                $amount = min($amount, $part_lot->getWithdrawableAmount());
            }
            if ($amount > 0) {
                $this->withdraw_add_helper->withdraw($part_lot, $amount, $message);
            }
        }

        if ($buildRequest->getAddBuildsToBuildsPart()) {
            $this->withdraw_add_helper->add($buildRequest->getBuildsPartLot(), $buildRequest->getNumberOfBuilds(), $message);
        }
    }

    /**
     * Calculates what it costs to build the given project N times, taking bulk pricing into account.
     */
    public function calculateCost(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ProjectCost
    {
        return $this->costOfProject($project, $number_of_builds, $currency, []);
    }

    /**
     * Builds the project like doBuild() and saves the result to the database, safe against concurrent requests: the
     * used lots (and the lot the builds are added to) are locked and reloaded inside a transaction, so that stock that
     * was reserved for a planned build in the meantime can not be taken, and concurrent builds can not both add to
     * the same old amount. The availability is checked again while withdrawing. If the build is refused, nothing is
     * saved. The ProjectBuildRequest has to be validated before, and the caller is responsible for checking the
     * permissions of the user for each stock operation.
     *
     * @return string|null Null if the build was saved, otherwise the translation key of the reason it was refused
     * @throws StockConflictException If the stock was changed in the meantime, so that it is not enough anymore
     */
    public function doBuildAndSave(ProjectBuildRequest $buildRequest): ?string
    {
        //Each lot once, also when several entries take from it
        $lots = array_values($buildRequest->getLotsOfBuild());
        //A newly created lot (without ID) is skipped by lockLots()
        $buildsPartLot = $buildRequest->getBuildsPartLot();
        if ($buildRequest->getAddBuildsToBuildsPart() && $buildsPartLot instanceof PartLot) {
            $lots[] = $buildsPartLot;
        }

        return $this->withdraw_add_helper->tryWithLockedLots($lots, function () use ($buildRequest, $buildsPartLot): ?string {
            if ($buildRequest->getAddBuildsToBuildsPart() && $buildsPartLot instanceof PartLot && $buildsPartLot->getID() !== null) {
                //The lot was reloaded by locking it, so it could have been moved to another part in the meantime. A meta
                //build part also takes the built units in a lot of one of its connected parts.
                if (!$this->isPartForBuiltUnits($buildsPartLot->getPart(), $buildRequest->getProject()->getBuildPart())) {
                    throw new StockConflictException('The builds part lot was moved to another part in the meantime!');
                }
                //Adding the builds would fail (e.g. its storage location is full), so refuse before withdrawing anything
                if (!$this->withdraw_add_helper->canAdd($buildsPartLot)) {
                    return 'project.build.flash.builds_lot_not_addable';
                }
            }

            //Flush already here, so that a newly created builds part lot gets an ID and can be logged
            $this->entityManager->flush();
            $this->doBuild($buildRequest);

            return null;
        });
    }

    /**
     * Calculates the total price to build the given project N times, taking bulk pricing into account.
     * Returns null if no BOM entry has any pricing information.
     */
    public function calculateTotalBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateCost($project, $number_of_builds, $currency)->total;
    }

    /**
     * Calculates the price to build one unit of the given project when ordering for N builds in total.
     * Returns null if no BOM entry has any pricing information.
     */
    public function calculateUnitBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateCost($project, $number_of_builds, $currency)->perBuild($number_of_builds)->total;
    }

    /**
     * Returns the total build price rounded up to 2 decimal places, ready for display.
     */
    public function roundedTotalBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateTotalBuildPrice($project, $number_of_builds, $currency)
            ?->toScale(2, RoundingMode::Up);
    }

    /**
     * Returns the unit build price rounded up to 2 decimal places, ready for display.
     */
    public function roundedUnitBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateUnitBuildPrice($project, $number_of_builds, $currency)
            ?->toScale(2, RoundingMode::Up);
    }

    /**
     * Returns the effective unit price for a single piece of the given BOM entry,
     * taking bulk pricing and minimum order amounts into account for N builds.
     * Returns BigDecimal::zero() when no pricing data is available.
     */
    public function getEntryUnitPrice(ProjectBOMEntry $entry, int $number_of_builds = 1, ?Currency $currency = null): BigDecimal
    {
        return $this->getEntryUnitCost($entry, $number_of_builds, $currency) ?? BigDecimal::zero();
    }

    /**
     * Returns the unit price of the given BOM entry, or null if it has no price. A meta part entry costs the price of
     * its meta part, by its price method, at the quantity of the entry.
     */
    public function getEntryUnitCost(ProjectBOMEntry $entry, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->unitCostOfEntry($entry, $number_of_builds, $currency, []);
    }

    /**
     * @param  array<int, true>  $visited  The projects being worked out, so that a cycle in stored data still ends
     */
    private function costOfProject(Project $project, int $number_of_builds, ?Currency $currency, array $visited): ProjectCost
    {
        $visited[spl_object_id($project)] = true;

        $total = BigDecimal::zero();
        $has_price = false;
        $unpriced = 0;

        foreach ($project->getBomEntries() as $entry) {
            $unit = $this->unitCostOfEntry($entry, $number_of_builds, $currency, $visited);
            if ($unit === null) {
                if ($entry->isPartBomEntry()) {
                    $unpriced++;
                }
                continue;
            }

            $has_price = true;
            $quantity = BigDecimal::fromFloatShortest($entry->getQuantity());
            $total = $total->plus($unit->multipliedBy($quantity)->multipliedBy($number_of_builds));
        }

        return new ProjectCost($has_price ? $total : null, $unpriced);
    }

    /**
     * @param  array<int, true>  $visited
     */
    private function unitCostOfEntry(ProjectBOMEntry $entry, int $number_of_builds, ?Currency $currency, array $visited): ?BigDecimal
    {
        $part = $entry->getPart();

        if (!$part instanceof Part) {
            $price = $entry->getPrice();
            if ($price === null) {
                return null;
            }

            return $this->pricedetailHelper->convertMoneyToCurrency($price, $entry->getPriceCurrency(), $currency);
        }

        //The build part of a sub-project costs one build of that project, whatever its kind
        $built_project = $part->getBuiltProject();
        if ($built_project instanceof Project) {
            if (isset($visited[spl_object_id($built_project)])) {
                return null;
            }

            return $this->costOfProject($built_project, 1, $currency, $visited)->total;
        }

        $quantity = $entry->getQuantity() * $number_of_builds;

        //A meta part costs its price by its price method, which applies the minimum order to each connected part
        if ($part->getKind()->allowsPriceMethod()) {
            return $this->pricedetailHelper->calculateMetaPartPrice($part, $quantity, $currency);
        }

        $min_order = $this->pricedetailHelper->getMinOrderAmount($part);
        $effective_quantity = $min_order !== null ? max($quantity, $min_order) : $quantity;

        return $this->pricedetailHelper->calculateAvgPrice($part, $effective_quantity, $currency);
    }
}

<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Services\LogSystem;

use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartKind;
use App\Entity\Parts\PartPriceMethod;
use App\Entity\PriceInformations\Currency;
use Brick\Math\BigDecimal;
use App\Entity\Parts\Tag;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Services\LogSystem\TimeTravel;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TimeTravelTest extends KernelTestCase
{

    private TimeTravel $service;
    private EntityManagerInterface $em;

    public function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(TimeTravel::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testUndeleteEntity(): void
    {
        $undeletedCategory = $this->service->undeleteEntity(Category::class, 100);

        $this->assertInstanceOf(Category::class, $undeletedCategory);
        $this->assertSame(100, $undeletedCategory->getId());
    }

    public function testApplyEntry(): void
    {
        $category = new Category();
        //Fake an ID
        $reflClass = new \ReflectionClass($category);
        $reflClass->getProperty('id')->setValue($category, 1000);

        $category->setName('Test Category');
        $category->setComment('Test Comment');

        $logEntry = new ElementEditedLogEntry($category);
        $logEntry->setOldData(['name' => 'Old Category', 'comment' => 'Old Comment']);

        $this->service->applyEntry($category, $logEntry);

        $this->assertSame('Old Category', $category->getName());
        $this->assertSame('Old Comment', $category->getComment());
    }

    public function testRevertEntityToTimestamp(): void
    {
        /** @var Category $category */
        $category = $this->em->find(Category::class, 1);

        $this->service->revertEntityToTimestamp($category, new \DateTime('2022-01-01 00:00:00'));

        //The category with 1 should have the name 'Test' at this timestamp
        $this->assertEquals('Test', $category->getName());
    }

    public function testApplyEntryWithNullOldBigDecimal(): void
    {
        $part = new Part();
        //Fake an ID
        (new \ReflectionClass($part))->getProperty('id')->setValue($part, 1000);
        $part->setName('Test Part');
        $part->setPriceUserValue(BigDecimal::of('12.5'));

        //A nullable big_decimal field that changed from null to a value logs null as the old value
        $logEntry = new ElementEditedLogEntry($part);
        $logEntry->setOldData(['priceUserValue' => null]);

        $this->service->applyEntry($part, $logEntry);

        $this->assertNull($part->getPriceUserValue());
    }

    public function testApplyEntryWithNullOldAssociation(): void
    {
        $part = new Part();
        //Fake an ID
        (new \ReflectionClass($part))->getProperty('id')->setValue($part, 1000);
        $part->setName('Test Part');
        $part->setFootprint($this->em->find(Footprint::class, 1));

        //A nullable link that changed from empty to an element logs null as the old value
        $logEntry = new ElementEditedLogEntry($part);
        $logEntry->setOldData(['footprint' => null]);

        $this->service->applyEntry($part, $logEntry);

        $this->assertNull($part->getFootprint());
    }

    public function testRevertSavedMetaPartAcrossChangesOfItsPriceFields(): void
    {
        $category = $this->em->find(Category::class, 1);
        $currency = $this->em->find(Currency::class, 1);

        $part = new Part();
        $part->setName('Time travel meta part');
        $part->setKind(PartKind::META);
        $part->setCategory($category);
        $this->em->persist($part);
        $this->em->flush();
        $id = $part->getID();

        $part->setPriceMethod(PartPriceMethod::USER_VALUE);
        $part->setPriceUserValue(BigDecimal::of('12.5'));
        $this->em->flush();
        $part->setPriceUserCurrency($currency);
        $this->em->flush();
        $part->setPriceMethod(PartPriceMethod::PRIMARY_SOURCE);
        $this->em->flush();

        //The log keeps whole seconds only, so the three changes are moved 10 seconds apart into the past
        $entries = $this->em->getRepository(ElementEditedLogEntry::class)
            ->findBy(['target_id' => $id], ['id' => 'ASC']);
        $this->assertCount(3, $entries);
        $timestamps = [];
        foreach ($entries as $i => $entry) {
            $timestamps[$i] = new \DateTimeImmutable(sprintf('-%d seconds', 30 - 10 * $i));
            $this->em->createQuery('UPDATE '.ElementEditedLogEntry::class.' log SET log.timestamp = :ts WHERE log.id = :id')
                ->setParameter('ts', $timestamps[$i], 'datetime_immutable')
                ->setParameter('id', $entry->getID())
                ->execute();
        }

        //Price method, user price and currency ID before each change
        $expected = [
            [PartPriceMethod::SYSTEM_DEFAULT, null, null],
            [PartPriceMethod::USER_VALUE, '12.5', null],
            [PartPriceMethod::USER_VALUE, '12.5', $currency->getID()],
        ];
        foreach ($expected as $i => [$method, $userPrice, $currencyId]) {
            $this->em->clear();
            $fresh = $this->em->find(Part::class, $id);

            $this->service->revertEntityToTimestamp($fresh, $timestamps[$i]->modify('-1 second'));

            $this->assertSame($method, $fresh->getPriceMethod(), "before change $i");
            if (null === $userPrice) {
                $this->assertNull($fresh->getPriceUserValue(), "before change $i");
            } else {
                $this->assertTrue($fresh->getPriceUserValue()?->isEqualTo($userPrice), "before change $i");
            }
            $this->assertSame($currencyId, $fresh->getPriceUserCurrency()?->getID(), "before change $i");
        }
    }

    public function testRevertingAPartRestoresTheNamesOfItsTags(): void
    {
        //Part 2 has the tags "Part2" and "test". "Part2" was renamed after the timestamp, which only the tag's history
        //records, not the part's
        $tag = $this->em->find(Tag::class, 9);
        $this->assertSame('Part2', $tag->getName());
        $this->logRename($tag, 'Before rename');

        $part = $this->em->find(Part::class, 2);
        $this->service->revertEntityToTimestamp($part, new \DateTime('-1 hour'));

        $this->assertSame(['Before rename', 'test'], $this->tagNames($part));
    }

    public function testRevertingAPartRestoresTheNamesOfTagsItDoesNotHaveAnymore(): void
    {
        //The tag "Removed" was removed from part 2 after the timestamp, and renamed before that removal
        $removed = new Tag();
        $removed->setName('Removed');
        $this->em->persist($removed);
        $this->em->flush();
        $this->logRename($removed, 'Before rename');

        $part = $this->em->find(Part::class, 2);
        $partEntry = new ElementEditedLogEntry($part);
        $partEntry->setOldData(['tags' => 'Part2,Removed,test']);
        $this->em->persist($partEntry);
        $this->em->flush();

        $this->service->revertEntityToTimestamp($part, new \DateTime('-1 hour'));

        $this->assertSame(['Before rename', 'Part2', 'test'], $this->tagNames($part));
    }

    private function logRename(Tag $tag, string $oldName): void
    {
        $entry = new ElementEditedLogEntry($tag);
        $entry->setOldData(['name' => $oldName]);
        $this->em->persist($entry);
        $this->em->flush();
    }

    /**
     * @return string[]
     */
    private function tagNames(Part $part): array
    {
        return array_map(static fn(Tag $tag): string => $tag->getName(), $part->getSortedTagEntities());
    }

    public function testRevertEntityToTimestampSkipsReservations(): void
    {
        //Reservations of planned builds are not historized, so they must not break the history view of a part lot
        $lot = $this->em->find(PartLot::class, 1);
        $this->assertInstanceOf(PartLot::class, $lot);
        $bomEntry = new ProjectBOMEntry();
        $lot->addReservation(new PartLotReservation(new PlannedBuild(), $bomEntry, $lot, 1.0));

        $this->service->revertEntityToTimestamp($lot, new \DateTime('2022-01-01 00:00:00'));

        $this->assertCount(1, $lot->getReservations());
    }
}

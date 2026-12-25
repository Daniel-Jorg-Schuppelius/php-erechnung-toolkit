<?php
/*
 * Created on   : Mon Sep 28 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OrderResponseLine.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Entities;

use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Enums\UnitCode;
use ERechnungToolkit\Traits\HasUnitCodeTrait;

/**
 * Line of an order response: what the supplier confirms for one order line
 * (quantity, price, delivery date), referenced by the order's line id.
 */
final class OrderResponseLine {
    use HasUnitCodeTrait;

    public function __construct(
        private string $lineId,
        private float $quantity,
        UnitCode|string $unitCode,
        private string $itemName = '',
        private ?Money $unitPrice = null,
        private ?string $sellersItemId = null,
        private ?string $buyersItemId = null,
        private ?DateTimeImmutable $deliveryDate = null,
        private ?string $note = null,
        private ?float $baseQuantity = null
    ) {
        $this->assignUnitCode($unitCode);
    }

    public function getLineId(): string {
        return $this->lineId;
    }

    public function getQuantity(): float {
        return $this->quantity;
    }

    public function getItemName(): string {
        return $this->itemName;
    }

    /** Price for {@see getBaseQuantity()} units, not for a single one. */
    public function getUnitPrice(): ?Money {
        return $this->unitPrice;
    }

    /** Quantity the unit price refers to (e.g. 100 = price per 100 units); null means 1. */
    public function getBaseQuantity(): ?float {
        return $this->baseQuantity;
    }

    public function getSellersItemId(): ?string {
        return $this->sellersItemId;
    }

    public function getBuyersItemId(): ?string {
        return $this->buyersItemId;
    }

    public function getDeliveryDate(): ?DateTimeImmutable {
        return $this->deliveryDate;
    }

    public function getNote(): ?string {
        return $this->note;
    }
}

<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HasUnitCodeTrait.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Traits;

use ERechnungToolkit\Enums\UnitCode;

/**
 * Mengeneinheit einer Position (BT-130). Geführt wird der Code als Text: die
 * Liste nach UN/ECE Rec 20/21 hat über 2000 Einträge, {@see UnitCode} nennt die
 * gebräuchlichen.
 */
trait HasUnitCodeTrait {
    private string $unitCodeValue;

    private function assignUnitCode(UnitCode|string $unitCode): void {
        $code = $unitCode instanceof UnitCode ? $unitCode->value : UnitCode::normalizeCode($unitCode);
        $this->unitCodeValue = $code !== '' ? $code : UnitCode::PIECE->value;
    }

    /**
     * Gebräuchliche Einheit als Enum; ein Code ohne eigenen Fall zählt hier als
     * Stück. Für Ausgabe und Anzeige gelten {@see getUnitCodeValue()},
     * {@see getUnitLabel()} und {@see getUnitAbbreviation()}.
     */
    public function getUnitCode(): UnitCode {
        return UnitCode::fromCode($this->unitCodeValue) ?? UnitCode::PIECE;
    }

    /** Der Einheitencode, wie er gelesen oder angegeben wurde. */
    public function getUnitCodeValue(): string {
        return $this->unitCodeValue;
    }

    /** Deutsche Bezeichnung; ohne eigenen Fall der Code selbst. */
    public function getUnitLabel(): string {
        return UnitCode::fromCode($this->unitCodeValue)?->label() ?? $this->unitCodeValue;
    }

    /** Abkürzung; ohne eigenen Fall der Code selbst. */
    public function getUnitAbbreviation(): string {
        return UnitCode::fromCode($this->unitCodeValue)?->abbreviation() ?? $this->unitCodeValue;
    }
}

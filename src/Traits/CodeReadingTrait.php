<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CodeReadingTrait.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Traits;

use CommonToolkit\Enums\CurrencyCode;
use ERechnungToolkit\Enums\{TaxCategory, UnitCode};
use ERechnungToolkit\Exceptions\UnsupportedCodeException;
use ERechnungToolkit\Helper\DecimalText;

/**
 * Codes und Mengen der Leser: Unbekanntes wird durchgereicht und vermerkt oder
 * abgelehnt, nie durch einen Vorgabewert ersetzt, ohne dass es auffällt.
 */
trait CodeReadingTrait {
    /** @var list<string> */
    private array $notices = [];

    /**
     * Hinweise des letzten parse()-Laufs, etwa zu unbekannten Codes. Sie nennen
     * die Stelle, nicht den Inhalt.
     *
     * @return list<string>
     */
    public function getNotices(): array {
        return $this->notices;
    }

    /**
     * Belegwährung (BT-5). Fehlt sie, zählt die Währung an den Beträgen, sonst EUR.
     *
     * @param iterable<string|null> $amountCurrencies `currencyID` der Belegsummen
     * @throws UnsupportedCodeException wenn ein Code angegeben, aber nicht bekannt ist
     */
    private function readCurrency(?string $text, string $field, iterable $amountCurrencies = []): CurrencyCode {
        $code = strtoupper(trim((string) $text));
        if ($code === '') {
            foreach ($amountCurrencies as $candidate) {
                $code = strtoupper(trim((string) $candidate));
                if ($code !== '') {
                    break;
                }
            }
            $code = $code !== '' ? $code : CurrencyCode::Euro->value;
            $this->notices[] = "Belegwährung ({$field}) fehlt, Beträge als {$this->knownCurrency($code, $field)->value} gelesen.";
        }

        return $this->knownCurrency($code, $field);
    }

    private function knownCurrency(string $code, string $field): CurrencyCode {
        return CurrencyCode::tryFrom($code) ?? throw UnsupportedCodeException::currency($code, $field);
    }

    /** Mengeneinheit (BT-130): ein unbekannter Code bleibt erhalten. */
    private function readUnitCode(?string $text, string $lineId): string {
        $raw = trim((string) $text);
        if ($raw === '') {
            $this->notices[] = "Position {$lineId}: Mengeneinheit fehlt, als Stück gelesen.";

            return UnitCode::PIECE->value;
        }

        $code = UnitCode::normalizeCode($raw);
        if ($code !== $raw) {
            $this->notices[] = "Position {$lineId}: Mengeneinheit ist kein Code nach UN/ECE Rec 20, als {$code} gelesen.";
        } elseif (!UnitCode::isCodeShaped($code)) {
            $this->notices[] = "Position {$lineId}: Mengeneinheit ist kein Code nach UN/ECE Rec 20, unverändert übernommen.";
        }

        return $code;
    }

    /** Menge (BT-129); 0 mit Hinweis, wenn dort keine Zahl steht. */
    private function readQuantity(?string $text, string $lineId): float {
        $quantity = DecimalText::parse($text);
        if ($quantity === null && trim((string) $text) !== '') {
            $this->notices[] = "Position {$lineId}: Menge ist keine Zahl, als 0 gelesen.";
        }

        return $quantity ?? 0.0;
    }

    /** Steuerkategorie (BT-151, BT-118, BT-95, BT-102): ein unbekannter Code bleibt erhalten. */
    private function readTaxCategory(string $text, string $place): TaxCategory|string {
        $code = strtoupper(trim($text));
        $known = TaxCategory::tryFrom($code);
        if ($known === null) {
            $this->notices[] = "{$place}: Steuerkategorie ist kein Code nach EN 16931, unverändert übernommen.";
        }

        return $known ?? $code;
    }
}

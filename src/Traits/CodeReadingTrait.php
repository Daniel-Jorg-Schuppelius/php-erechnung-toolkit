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
use CommonToolkit\Helper\Data\{DateHelper, NumberHelper};
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Enums\{TaxCategory, UnitCode};
use ERechnungToolkit\Exceptions\UnsupportedCodeException;
use ERechnungToolkit\Helper\{DecimalText, LineAmountCalculator};
use RuntimeException;

/**
 * Codes, Mengen, Beträge und Daten der Leser: Unbekanntes wird durchgereicht und
 * vermerkt oder abgelehnt, nie durch einen Vorgabewert ersetzt, ohne dass es auffällt.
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

    /**
     * Zahlenfeld eines Festformats ohne Dezimalzeichen; leer heißt 0. Steht dort etwas
     * anderes als Ziffern, ist das Ergebnis null, und der Hinweis nennt das Feld.
     */
    private function readDigits(string $text, string $place, string $field, bool $required = true): ?int {
        $digits = trim($text);
        if ($digits !== '' && !ctype_digit($digits)) {
            $this->notices[] = "{$place}: {$field} ist keine Zahl, " . ($required ? 'als 0 gelesen.' : 'nicht übernommen.');

            return null;
        }

        return (int) $digits;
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

    /**
     * Steuersatz (BT-152, BT-119, BT-96, BT-103); 0 mit Hinweis, wenn er fehlt oder
     * dort keine Zahl steht. „Nicht steuerbar“ hat keinen Satz (BR-O-05).
     */
    private function readTaxPercent(?string $text, ?string $categoryCode, string $place): float {
        $percent = DecimalText::parse($text);
        if ($percent === null && (trim((string) $text) !== '' || TaxCategory::codeHasRate(strtoupper(trim((string) $categoryCode))))) {
            $this->notices[] = "{$place}: Steuersatz " . (trim((string) $text) === '' ? 'fehlt' : 'ist keine Zahl') . ', als 0 gelesen.';
        }

        return $percent ?? 0.0;
    }

    /** Prozentsatz eines Rabatts oder Zuschlags; null, wenn er fehlt oder unlesbar ist. */
    private function readPercentOrNull(?string $text, string $place): ?float {
        $percent = DecimalText::parse($text);
        if ($percent === null && trim((string) $text) !== '') {
            $this->notices[] = "{$place}: Prozentsatz ist keine Zahl, nicht übernommen.";
        }

        return $percent;
    }

    /** Pflichtbetrag; 0 mit Hinweis, wenn er fehlt oder unlesbar ist. */
    private function readAmount(?string $text, CurrencyCode $currency, string $place): Money {
        return $this->readAmountOrNull($text, $currency, $place, true) ?? Money::zero($currency);
    }

    /** Betrag; null, wenn er fehlt oder unlesbar ist. */
    private function readAmountOrNull(?string $text, CurrencyCode $currency, string $place, bool $required = false): ?Money {
        return Money::ofNullable($this->decimalText($text, $place, $required), $currency);
    }

    /** Einzelpreis (BT-146) mit den Stellen der Quelle; 0 mit Hinweis, wenn er fehlt oder unlesbar ist. */
    private function readUnitPrice(?string $text, CurrencyCode $currency, string $place): Money {
        return $this->readUnitPriceOrNull($text, $currency, $place, true) ?? Money::zero($currency);
    }

    /** Einzelpreis mit den Stellen der Quelle; null, wenn er fehlt oder unlesbar ist. */
    private function readUnitPriceOrNull(?string $text, CurrencyCode $currency, string $place, bool $required = false): ?Money {
        return LineAmountCalculator::unitPriceOrNull($this->decimalText($text, $place, $required), $currency);
    }

    /**
     * Dezimaltext nach xsd:decimal. Eine eindeutige andere Schreibweise zählt mit
     * Hinweis; „1,234“ wird nicht geraten, es kann 1,234 oder 1234 heißen.
     */
    private function decimalText(?string $text, string $place, bool $required): ?string {
        $text = trim((string) $text);
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $text) === 1) {
            return $text;
        }

        $value = preg_match('/^[+-]?\d{1,3},\d{3}$/', $text) === 1 ? null : NumberHelper::normalizeDecimalStringOrNull($text);
        if ($value !== null) {
            $this->notices[] = "{$place}: Betrag steht nicht in der Schreibweise mit Dezimalpunkt, umgerechnet übernommen.";
        } elseif ($text !== '' || $required) {
            $this->notices[] = "{$place}: Betrag " . ($text === '' ? 'fehlt' : 'ist nicht lesbar') . ($required ? ', als 0 gelesen.' : ', nicht übernommen.');
        }

        return $value;
    }

    /**
     * Pflichtdatum eines Belegs. Leer, unmöglich oder unlesbar heißt: Es fehlt.
     * Heute einzusetzen, machte daraus ein falsches, aber glaubhaftes Datum.
     *
     * @throws RuntimeException wenn kein Datum da ist
     */
    private function readRequiredDate(?string $text, string $field): DateTimeImmutable {
        return $this->dateFromText($text) ?? $this->logErrorAndThrow(RuntimeException::class, "Missing or invalid {$field}");
    }

    /** Optionales Datum; null mit Hinweis, wenn dort kein Datum steht. */
    private function readDate(?string $text, string $field): ?DateTimeImmutable {
        $date = $this->dateFromText($text);
        if ($date === null && trim((string) $text) !== '') {
            $this->notices[] = "{$field}: Datum ist nicht lesbar, nicht übernommen.";
        }

        return $date;
    }

    /**
     * Kalendertag aus xsd:date, aus CCYYMMDD (UNTDID 2379, Format 102) oder aus
     * TT.MM.JJJJ. Uhrzeit und Zeitzone dahinter verschieben den Tag nicht.
     */
    private function dateFromText(?string $text): ?DateTimeImmutable {
        $day = (string) preg_replace(
            ['/^(\d{4}-\d{2}-\d{2})(?:T\d{2}:\d{2}[\d:.]*)?(?:Z|[+-]\d{2}:\d{2})?$/', '/^(\d{8})\d{4}(?:\d{2})?$/'],
            '$1',
            trim((string) $text)
        );
        // Das Format legt die Schreibweise fest: `Y` nähme sonst auch ein zweistelliges Jahr.
        $format = match (1) {
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) => '!Y-m-d',
            preg_match('/^\d{8}$/', $day) => '!Ymd',
            preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $day) => '!d.m.Y',
            default => null,
        };
        if ($format === null || !DateHelper::isValidDate($day, [$format])) {
            return null;
        }

        return DateTimeImmutable::createFromFormat($format, $day) ?: null;
    }
}

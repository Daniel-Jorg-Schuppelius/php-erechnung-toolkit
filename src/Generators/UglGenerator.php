<?php
/*
 * Created on   : Sat Jun 27 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : UglGenerator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use CommonToolkit\ValueObjects\{Decimal, Money};
use ERechnungToolkit\Entities\{AllowanceCharge, Order, OrderLine};
use ERechnungToolkit\Enums\AllowanceChargeReasonCode;
use ERechnungToolkit\Helper\DecimalText;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;

/**
 * Generator for UGL 5.0 order documents (GC-Gruppe / SHK trade interface).
 *
 * UGL ("UeberGabeschnittstelle Lang") is a fixed-width ASCII record format used
 * for order data exchange between craftsmen (Handwerker, HW) and wholesalers
 * (Großhandel, GH) in the German sanitary/heating/plumbing trade. Unlike the XML
 * formats (UBL/Order-X/openTRANS) it is byte-positional: every record is exactly
 * 350 bytes, terminated by CR/LF; numeric fields are right-aligned, zero-padded
 * with an implicit decimal point; alphanumeric fields are left-aligned, space-
 * padded.
 *
 * This generator maps the shared {@see Order} entity onto a craftsman->wholesaler
 * order (Anfrageart `BE` = Lieferauftrag): one KOP header, one POA per line, one
 * END trailer. The buyer is the craftsman (sender), the seller the wholesaler.
 *
 * Record sequence: KOP, POA*, END.
 *
 * @see https://www.gc-gruppe.de — UGL 5.0 specification
 */
final class UglGenerator {
    use ErrorLog;

    private const RECORD_LENGTH = 350;
    private const VERSION = '05.00';
    private const EOL = "\r\n";

    /** Output codepage — UGL uses a single-byte (Datanorm 4.0) charset. */
    private const ENCODING = 'ISO-8859-1';

    /** Anfrageart `BE` = Lieferauftrag des Handwerkers beim Großhandel (purchase order). */
    public const TYPE_ORDER = 'BE';

    /** UN/ECE unit code -> UGL Mengeneinheit (3 chars). */
    private const UNIT_MAP = [
        'H87' => 'ST',  // Stück / piece
        'C62' => 'ST',  // one
        'HUR' => 'STD', // hour
        'MTR' => 'M',   // metre
        'MTK' => 'QM',  // square metre
        'MTQ' => 'CBM', // cubic metre
        'KGM' => 'KG',  // kilogram
        'LTR' => 'L',   // litre
    ];

    /** Preiseinheit nach Datanorm 4.0: Code -> Einheiten, auf die sich der Preis bezieht. */
    private const PRICE_UNITS = ['0' => 1, '1' => 10, '2' => 100, '3' => 1000];

    /** Größter Wert des elfstelligen Preisfelds (zwei Nachkommastellen). */
    private const PRICE_MAX = '999999999.99';

    private const PRICE_WORK_SCALE = 12;

    /**
     * Generates a UGL 5.0 order (KOP + POA* + END).
     *
     * UGL kennt weder Vorzeichen noch einen Rabatt auf die ganze Bestellung. Ein
     * anderer Betrag als in der Bestellung ginge unbemerkt an den Großhändler,
     * deshalb wird abgelehnt, was sich nicht abbilden lässt.
     *
     * @param  string  $anfrageart  KOP record type code (default `BE` = order)
     * @param  string|null  $buyerCustomerNo  craftsman's customer no. at the wholesaler (KOP 4-13)
     * @param  string|null  $supplierNo  wholesaler's supplier no. at the craftsman (KOP 14-23)
     *
     * @throws InvalidArgumentException bei einem Nachlass auf die Bestellung, einem
     *                                  negativen Wert oder einem Wert, der nicht ins Feld passt
     */
    public function generateOrder(
        Order $order,
        string $anfrageart = self::TYPE_ORDER,
        ?string $buyerCustomerNo = null,
        ?string $supplierNo = null
    ): string {
        $this->logDebug('Generating UGL order', ['id' => $order->getId(), 'type' => $anfrageart]);

        $records = [];
        $records[] = $this->kop($order, $anfrageart, $buyerCustomerNo, $supplierNo);

        if ($order->getDeliveryAddress() !== null) {
            $records[] = $this->adr($order);
        }

        $position = 0;
        foreach ($order->getLines() as $line) {
            $position++;
            $records[] = $this->poa($line, $position);
            if ($line->getNote() !== null && trim($line->getNote()) !== '') {
                $records[] = $this->pot($line, $position); // Positionstext direkt nach der Position
            }
        }

        // Dokumentweite Zuschläge (Fracht, Verpackung …) als eigenständige POZ-Sätze.
        foreach ($order->getAllowanceCharges() as $charge) {
            if ($charge->isCharge()) {
                $records[] = $this->poz($charge);
            } elseif (!$charge->getAmount()->isZero()) {
                throw new InvalidArgumentException('UGL kennt keinen Nachlass auf die ganze Bestellung; er gehört in die Positionspreise.');
            }
        }

        $records[] = $this->end();

        $out = '';
        foreach ($records as $record) {
            $out .= $record . self::EOL;
        }

        return $out;
    }

    private function kop(Order $order, string $anfrageart, ?string $buyerCustomerNo, ?string $supplierNo): string {
        $buyer = $order->getBuyer();
        $deliveryDate = $order->getRequestedDeliveryStartDate() ?? $order->getIssueDate();
        $note = $order->getNotes()[0] ?? '';

        $rec = $this->blank();
        $rec = $this->putAlpha($rec, 1, 3, 'KOP');
        $rec = $this->putAlpha($rec, 4, 13, (string) ($buyerCustomerNo ?? $order->getBuyerReference() ?? ''));
        $rec = $this->putAlpha($rec, 14, 23, (string) ($supplierNo ?? ''));
        $rec = $this->putAlpha($rec, 24, 25, $anfrageart);
        $rec = $this->putAlpha($rec, 26, 40, $order->getId());
        $rec = $this->putAlpha($rec, 41, 90, $note);
        $rec = $this->putAlpha($rec, 91, 105, (string) ($order->getSalesOrderId() ?? ''));
        $rec = $this->putAlpha($rec, 106, 113, $deliveryDate->format('Ymd'));
        $rec = $this->putAlpha($rec, 114, 116, $order->getCurrency()->value);
        $rec = $this->putAlpha($rec, 117, 121, self::VERSION);
        $rec = $this->putAlpha($rec, 122, 161, (string) ($buyer->getContactName() ?? ''));
        $rec = $this->putAlpha($rec, 162, 169, $order->getIssueDate()->format('Ymd'));
        $rec = $this->putAlpha($rec, 170, 209, (string) ($buyer->getContactName() ?? $buyer->getName()));

        return $rec;
    }

    private function adr(Order $order): string {
        /** @var \ERechnungToolkit\Entities\PostalAddress $address */
        $address = $order->getDeliveryAddress();
        $street = (string) ($address->getStreetName() ?? '');
        if ($address->getBuildingNumber() !== null) {
            $street .= ' ' . $address->getBuildingNumber();
        }
        $country = $address->getCountryCode();

        $rec = $this->blank();
        $rec = $this->putAlpha($rec, 1, 3, 'ADR');
        $rec = $this->putAlpha($rec, 4, 33, (string) ($order->getDeliveryName() ?? ''));
        $rec = $this->putAlpha($rec, 94, 123, $street);
        if ($country !== null && $country !== 'DE') {
            $rec = $this->putAlpha($rec, 124, 126, $country); // leer = Deutschland
        }
        $rec = $this->putAlpha($rec, 127, 132, (string) ($address->getPostalCode() ?? ''));
        $rec = $this->putAlpha($rec, 133, 162, (string) ($address->getCity() ?? ''));
        if ($order->getDeliveryContact() !== null) {
            $rec = $this->putAlpha($rec, 245, 294, $order->getDeliveryContact());
        }
        if ($order->getDeliveryNote() !== null) {
            $rec = $this->putAlpha($rec, 295, 344, $order->getDeliveryNote());
        }

        return $rec;
    }

    private function poa(OrderLine $line, int $position): string {
        $rec = $this->blank();
        $rec = $this->putAlpha($rec, 1, 3, 'POA');
        $rec = $this->putNum($rec, 4, 13, (float) $position, 0);
        $rec = $this->putNum($rec, 14, 23, 0.0, 0);
        $rec = $this->putAlpha($rec, 24, 38, (string) ($line->getSellersItemId() ?? ''));
        $rec = $this->putNum($rec, 39, 49, $line->getQuantity(), 3);
        $rec = $this->putAlpha($rec, 50, 89, $line->getItemName());
        $rec = $this->putAlpha($rec, 90, 129, (string) ($line->getItemDescription() ?? ''));
        [$price, $priceUnit] = $this->priceWithUnit($line);
        $rec = $this->putNum($rec, 130, 140, $price, 2);
        $rec = $this->putAlpha($rec, 141, 141, $priceUnit);
        $rec = $this->putNum($rec, 142, 152, $line->getNetAmount(), 2);
        $rec = $this->putNum($rec, 153, 157, 0.0, 2); // Rabatt 1
        $rec = $this->putNum($rec, 158, 162, 0.0, 2); // Rabatt 2
        $rec = $this->putAlpha($rec, 181, 181, ' ');  // Originalposition
        $rec = $this->putAlpha($rec, 182, 182, 'H');  // reguläre Artikel-Hauptposition
        $rec = $this->putAlpha($rec, 184, 186, $this->unit($line->getUnitCodeValue()));
        $rec = $this->putAlpha($rec, 187, 187, '2');  // Brutto-Einzelpreis + Netto-Positionswert gefüllt
        $rec = $this->putAlpha($rec, 188, 188, 'B');  // Bestellware
        $rec = $this->putNum($rec, 189, 193, $line->getTaxPercent() ?? 0.0, 2);

        return $rec;
    }

    /**
     * Preisfeld und Preiseinheit: Das Feld fasst zwei Nachkommastellen, ein
     * Preis von 0,0456 geht deshalb als 4,56 je 100. Reicht keine Einheit,
     * verliert die größte noch passende am wenigsten.
     *
     * @return array{0: Money, 1: string}
     */
    private function priceWithUnit(OrderLine $line): array {
        $unitPrice = $line->getUnitPrice();
        $base = DecimalText::decimal($line->getBaseQuantity() ?? 1.0);
        $price = $unitPrice->getDecimal()->dividedBy($base, self::PRICE_WORK_SCALE);
        $priceUnit = '0';
        foreach (self::PRICE_UNITS as $code => $units) {
            $candidate = $unitPrice->getDecimal()->times(Decimal::of($units))->dividedBy($base, self::PRICE_WORK_SCALE);
            if ($candidate->abs()->withScale(2)->greaterThan(Decimal::of(self::PRICE_MAX))) {
                break;
            }
            [$price, $priceUnit] = [$candidate, (string) $code];
            if ($price->equals($price->withScale(2))) {
                break;
            }
        }

        return [Money::of($price->getValue(), $unitPrice->getCurrency(), 2), $priceUnit];
    }

    private function pot(OrderLine $line, int $position): string {
        $note = $this->singleLine((string) $line->getNote());

        $rec = $this->blank();
        $rec = $this->putAlpha($rec, 1, 3, 'POT');
        $rec = $this->putNum($rec, 4, 13, (float) $position, 0);
        $rec = $this->putNum($rec, 14, 23, 0.0, 0);
        $rec = $this->putAlpha($rec, 24, 63, mb_substr($note, 0, 40));    // Infotext 1
        $rec = $this->putAlpha($rec, 64, 103, mb_substr($note, 40, 40));  // Infotext 2
        $rec = $this->putAlpha($rec, 104, 143, mb_substr($note, 80, 40)); // Infotext 3
        $rec = $this->putAlpha($rec, 162, 162, 'T');                      // Kennzeichen Textanfang

        return $rec;
    }

    private function poz(AllowanceCharge $charge): string {
        [$type, $label] = $this->surchargeType($charge);

        $rec = $this->blank();
        $rec = $this->putAlpha($rec, 1, 3, 'POZ');
        $rec = $this->putNum($rec, 4, 13, 0.0, 0);  // Positionsnummer HW (eigenständig)
        $rec = $this->putNum($rec, 14, 23, 0.0, 0); // Positionsnummer GH
        $rec = $this->putAlpha($rec, 24, 25, $type);
        $rec = $this->putAlpha($rec, 26, 105, $label);
        $rec = $this->putNum($rec, 106, 116, 0.0, 2);                  // Tagespreis (keine DEL-Notierung)
        $rec = $this->putNum($rec, 117, 127, $charge->getAmount(), 2); // Netto-Positionswert (Zuschlagsgesamtwert)

        return $rec;
    }

    /**
     * Mappt einen Zuschlag auf UGL-Zuschlagstyp + Bezeichnung. Bekannte
     * Datanorm-Typen ohne Pflicht-Bezeichnung; sonst Typ 99 mit Bezeichnung.
     *
     * @return array{0: string, 1: string}
     */
    private function surchargeType(AllowanceCharge $charge): array {
        $type = match ($charge->getReasonCode()) {
            AllowanceChargeReasonCode::FREIGHT => '07', // Fracht
            AllowanceChargeReasonCode::PACKING => '01', // Verpackung
            default => '99',                            // nicht definiert -> Bezeichnung Pflicht
        };

        return [$type, (string) ($charge->getReason() ?? '')];
    }

    private function end(): string {
        return $this->putAlpha($this->blank(), 1, 3, 'END');
    }

    private function unit(string $code): string {
        return self::UNIT_MAP[$code] ?? $code;
    }

    private function blank(): string {
        return str_repeat(' ', self::RECORD_LENGTH);
    }

    /**
     * Writes a left-aligned, space-padded alphanumeric field (1-based positions,
     * inclusive). The value is converted to the single-byte UGL codepage *first*
     * so that field placement stays byte-aligned even with multi-byte input
     * (e.g. UTF-8 umlauts), keeping every record exactly {@see RECORD_LENGTH}.
     */
    private function putAlpha(string $record, int $from, int $to, string $value): string {
        $length = $to - $from + 1;
        $value = substr($this->encode($value), 0, $length);
        $value = str_pad($value, $length); // right-pad to byte length

        return $this->place($record, $from, $value, $length);
    }

    /**
     * Writes a right-aligned, zero-padded numeric field with implicit decimals.
     * Money wird über seine Minor Units skaliert (kein float-Zwischenschritt).
     */
    private function putNum(string $record, int $from, int $to, Money|float $value, int $decimals): string {
        $length = $to - $from + 1;
        $amount = ($value instanceof Money ? $value->getDecimal() : DecimalText::decimal($value))->withScale($decimals);
        $digits = str_replace('.', '', $amount->getValue());
        if ($amount->isNegative() || strlen($digits) > $length) {
            throw new InvalidArgumentException(sprintf(
                '%s passt nicht in das UGL-Feld %s %d-%d (%d Stellen, davon %d Nachkommastellen, ohne Vorzeichen).',
                $amount->getValue(),
                substr($record, 0, 3),
                $from,
                $to,
                $length,
                $decimals
            ));
        }
        $digits = str_pad($digits, $length, '0', STR_PAD_LEFT);

        return $this->place($record, $from, $digits, $length);
    }

    private function place(string $record, int $from, string $value, int $length): string {
        return substr_replace($record, $value, $from - 1, $length);
    }

    /** Ein Umbruch im Feld beendet den Satz; der Rest würde als eigener Satz gelesen. */
    private function singleLine(string $value): string {
        return (string) preg_replace('/\r\n|[\x00-\x1F\x7F]/', ' ', $value);
    }

    /** Converts a UTF-8 field value to the single-byte UGL codepage (1 byte/char). */
    private function encode(string $value): string {
        $value = $this->singleLine($value);
        $encoded = @iconv('UTF-8', self::ENCODING . '//TRANSLIT', $value);

        return $encoded !== false ? $encoded : $value;
    }
}

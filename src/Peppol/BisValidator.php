<?php
/*
 * Created on   : Wed Aug 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BisValidator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Peppol;

use CommonToolkit\Enums\RoundingMode;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\ValueObjects\Decimal;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ERechnungToolkit\Contracts\ValidatorInterface;
use ERechnungToolkit\Enums\{AttachmentMimeCode, ERechnungProfile, TaxCategory, ValidationSeverity};
use ERechnungToolkit\Exceptions\MalformedXmlException;
use ERechnungToolkit\Generators\UblSerializer;
use ERechnungToolkit\Helper\XmlLoader;
use ERechnungToolkit\Validators\{ValidationMessage, ValidationResult};
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use RuntimeException;

/**
 * Prüfung einer UBL-Rechnung gegen die Kernregeln von Peppol BIS Billing 3.0.
 *
 * **Teilmenge, kein Konformitätsnachweis.** Die vollständigen BIS-Regeln liegen
 * als Schematron/XSLT 2.0 vor und lassen sich in reinem PHP (libxslt = XSLT 1.0)
 * nicht ausführen - dafür ist der externe Java-Validator zuständig
 * ({@see \ERechnungToolkit\Validators\KositValidator}). Dieser Validator deckt
 * die Regeln ab, die ohne Schematron entscheidbar sind und die in der Praxis
 * die meisten Ablehnungen verursachen:
 *
 * - EN 16931 Pflichtfelder BR-01 bis BR-16, BR-62/BR-63 (Schema der elektronischen Adresse);
 * - Summenregeln BR-CO-10 bis BR-CO-17 und die Steueraufschlüsselung je Kategorie
 *   (BR-S-01, BR-S-08, BR-Z-09 …), mit der Rundung und Toleranz des Schematrons;
 * - Codelisten für Rechnungsart, Währung und Steuerkategorie (BR-CL-01, -03, -04, -17, -18);
 * - Peppol-Zusatzregeln PEPPOL-EN16931-R001, -R003, -R004, -R010, -R020, -R053.
 *
 * Für den vollständigen Nachweis kann ein Schematron-Validator injiziert
 * werden; dessen Meldungen werden dann mit den eigenen zusammengeführt.
 *
 * Beispiel:
 * ```php
 * $result = (new BisValidator())->validate($ublXml);
 * foreach ($result->getErrors() as $error) {
 *     echo $error . PHP_EOL;
 * }
 * ```
 *
 * @see https://docs.peppol.eu/poacc/billing/3.0/ Peppol BIS Billing 3.0
 */
final class BisValidator implements ValidatorInterface {
    use ErrorLog;

    /** Name des Prüfszenarios in {@see ValidationResult::getScenarioName()}. */
    public const SCENARIO = 'Peppol BIS Billing 3.0 (Kernregeln, Teilmenge)';

    /** Präfix, das die Customization-ID laut PEPPOL-EN16931-R004 haben muss. */
    public const CUSTOMIZATION_PREFIX = 'urn:cen.eu:en16931:2017';

    /** Kennung der Extension XRechnung in BT-24. */
    private const XRECHNUNG_EXTENSION = '#conformant#urn:xeinkauf.de:kosit:extension:xrechnung';

    /** Kategorien, die je Steuersatz aufgeschlüsselt werden. */
    private const RATED_CATEGORIES = ['S', 'L', 'M'];

    /** Regelgruppe je Steuerkategorie; Split Payment (B) hat keine eigenen Rechenregeln. */
    private const CATEGORY_RULES = [
        'S' => 'BR-S', 'Z' => 'BR-Z', 'E' => 'BR-E', 'AE' => 'BR-AE', 'K' => 'BR-IC',
        'G' => 'BR-G', 'O' => 'BR-O', 'L' => 'BR-AF', 'M' => 'BR-AG',
    ];

    /** UNTDID 1001 für Rechnungen, Stand der Prüfregeln EN 16931 (BR-CL-01). */
    private const INVOICE_TYPES = '71 80 81 82 84 102 130 202 203 204 211 218 219 295 325 326 331 380 382 383 384 385 386 387 388 389 390 '
        . '393 394 395 456 457 471 472 473 500 501 502 503 527 553 575 623 633 751 780 817 870 875 876 877 935';

    /** UNTDID 1001 für Gutschriften (BR-CL-01). */
    private const CREDIT_NOTE_TYPES = '81 83 261 262 296 308 381 396 420 458 532';

    /** ISO 4217, Stand der Prüfregeln EN 16931 (BR-CL-03, BR-CL-04). */
    private const CURRENCIES = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BOV BRL BSD BTN BWP BYN BZD CAD CDF CHE CHF CHW CLF '
        . 'CLP CNH CNY COP COU CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR '
        . 'ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR '
        . 'MVR MWK MXN MXV MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP '
        . 'SLE SOS SRD SSP STD SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD USN UYI UYU UYW UZS VES VED VND VUV WST XAF XAG '
        . 'XAU XBA XBB XBC XBD XCD XDR XOF XPD XPF XPT XSU XTS XUA XXX YER ZAR ZMW ZWG';

    public function __construct(private readonly ?ValidatorInterface $schematronValidator = null) {}

    /**
     * Die Kernregeln laufen ohne externe Abhängigkeiten; ein injizierter
     * Schematron-Validator muss zusätzlich verfügbar sein.
     */
    public function isAvailable(): bool {
        return $this->schematronValidator === null || $this->schematronValidator->isAvailable();
    }

    public function validate(string $xml): ValidationResult {
        $messages = [];

        try {
            $document = $this->load($xml);
            $root = $document->documentElement;
        } catch (InvalidArgumentException $exception) {
            return new ValidationResult(false, false, [
                new ValidationMessage(ValidationSeverity::ERROR, 'TK-PEPPOL-XML', $exception->getMessage()),
            ], self::SCENARIO);
        }

        if (!$root instanceof DOMElement || !in_array($root->localName, ['Invoice', 'CreditNote'], true)) {
            return new ValidationResult(false, false, [
                new ValidationMessage(
                    ValidationSeverity::ERROR,
                    'TK-PEPPOL-ROOT',
                    'Erwartet wird eine UBL-Invoice oder -CreditNote, gefunden: ' . ($root instanceof DOMElement ? $root->localName : 'kein Element') . '.'
                ),
            ], self::SCENARIO);
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('cbc', UblSerializer::CBC_NS);
        $xpath->registerNamespace('cac', UblSerializer::CAC_NS);

        $isCreditNote = $root->localName === 'CreditNote';
        $lineElement = $isCreditNote ? 'cac:CreditNoteLine' : 'cac:InvoiceLine';

        $messages = array_merge(
            $messages,
            $this->checkHeader($xpath, $root, $isCreditNote),
            $this->checkParties($xpath, $root),
            $this->checkTotals($xpath, $root, $lineElement),
            $this->checkCodeLists($xpath, $root, $isCreditNote),
            $this->checkPeppolRules($xpath, $root),
            $this->checkAttachments($xpath, $root)
        );

        if ($this->schematronValidator !== null && $this->schematronValidator->isAvailable()) {
            $messages = array_merge($messages, $this->schematronValidator->validate($xml)->getMessages());
        }

        $hasErrors = $this->hasErrors($messages);

        return new ValidationResult(!$hasErrors, !$hasErrors, $messages, self::SCENARIO);
    }

    public function validateFile(string $filePath): ValidationResult {
        if (!File::isFile($filePath)) {
            $this->logErrorAndThrow(RuntimeException::class, "Datei nicht gefunden: $filePath");
        }

        $xml = File::tryRead($filePath);
        if ($xml === null) {
            $this->logErrorAndThrow(RuntimeException::class, "Datei konnte nicht gelesen werden: $filePath");
        }

        return $this->validate((string) $xml);
    }

    /**
     * Prüft zusätzlich den SBDH-Umschlag gegen die Envelope-Regeln von Peppol
     * (Dokumenttyp und Prozess passen zur Nutzlast, COUNTRY_C1 vorhanden) und
     * anschließend die Nutzlast selbst.
     */
    public function validateEnvelope(string $sbdhEnvelopeXml): ValidationResult {
        $messages = [];

        try {
            $sbdh = Sbdh::parse($sbdhEnvelopeXml);
            $payload = Sbdh::payloadOf($sbdhEnvelopeXml);
        } catch (InvalidArgumentException $exception) {
            return new ValidationResult(false, false, [
                new ValidationMessage(ValidationSeverity::ERROR, 'TK-PEPPOL-SBDH', $exception->getMessage()),
            ], self::SCENARIO);
        }

        if ($sbdh->getSenderCountry() === null) {
            $messages[] = new ValidationMessage(
                ValidationSeverity::ERROR,
                'TK-PEPPOL-SBDH-C1',
                'Der Umschlag muss den Scope COUNTRY_C1 mit dem Land des Absenders enthalten (Peppol Envelope 2.0).'
            );
        }

        try {
            $payloadTypeId = DocumentTypeId::fromUbl($payload);
            if (!$payloadTypeId->equals($sbdh->getDocumentTypeId())) {
                $messages[] = new ValidationMessage(
                    ValidationSeverity::ERROR,
                    'TK-PEPPOL-SBDH-DOCID',
                    sprintf(
                        'DOCUMENTID des Umschlags (%s) passt nicht zur Nutzlast (%s).',
                        $sbdh->getDocumentTypeId()->getValue(),
                        $payloadTypeId->getValue()
                    )
                );
            }
        } catch (InvalidArgumentException $exception) {
            $messages[] = new ValidationMessage(ValidationSeverity::ERROR, 'TK-PEPPOL-SBDH-DOCID', $exception->getMessage());
        }

        $payloadResult = $this->validate($payload);
        $messages = array_merge($messages, $payloadResult->getMessages());
        $hasErrors = $this->hasErrors($messages);

        return new ValidationResult(!$hasErrors, !$hasErrors, $messages, self::SCENARIO);
    }

    /**
     * EN 16931: Pflichtangaben im Rechnungskopf (BR-01 bis BR-05).
     *
     * @return list<ValidationMessage>
     */
    private function checkHeader(DOMXPath $xpath, DOMElement $root, bool $isCreditNote): array {
        $typeCodeElement = $isCreditNote ? 'cbc:CreditNoteTypeCode' : 'cbc:InvoiceTypeCode';

        $rules = [
            ['BR-01', 'cbc:CustomizationID', 'Die Rechnung muss eine Spezifikationskennung (BT-24) enthalten.'],
            ['BR-02', 'cbc:ID', 'Die Rechnung muss eine Rechnungsnummer (BT-1) enthalten.'],
            ['BR-03', 'cbc:IssueDate', 'Die Rechnung muss ein Rechnungsdatum (BT-2) enthalten.'],
            ['BR-04', $typeCodeElement, 'Die Rechnung muss einen Rechnungstyp-Code (BT-3) enthalten.'],
            ['BR-05', 'cbc:DocumentCurrencyCode', 'Die Rechnung muss einen Währungscode (BT-5) enthalten.'],
        ];

        $messages = [];
        foreach ($rules as [$code, $expression, $text]) {
            if ($this->text($xpath, $expression, $root) === null) {
                $messages[] = new ValidationMessage(ValidationSeverity::ERROR, $code, $text, $expression);
            }
        }

        return $messages;
    }

    /**
     * EN 16931: Verkäufer- und Käuferangaben (BR-06 bis BR-11, BR-62/BR-63).
     *
     * @return list<ValidationMessage>
     */
    private function checkParties(DOMXPath $xpath, DOMElement $root): array {
        $parties = [
            ['cac:AccountingSupplierParty/cac:Party', 'Verkäufer', 'BR-06', 'BR-08', 'BR-09', 'BR-62', 'BT-27', 'BT-34'],
            ['cac:AccountingCustomerParty/cac:Party', 'Käufer', 'BR-07', 'BR-10', 'BR-11', 'BR-63', 'BT-44', 'BT-49'],
        ];

        $messages = [];
        foreach ($parties as [$base, $label, $nameRule, $addressRule, $countryRule, $endpointRule, $nameTerm, $endpointTerm]) {
            $name = $this->text($xpath, $base . '/cac:PartyLegalEntity/cbc:RegistrationName', $root)
                ?? $this->text($xpath, $base . '/cac:PartyName/cbc:Name', $root);
            if ($name === null) {
                $messages[] = new ValidationMessage(ValidationSeverity::ERROR, $nameRule, "Der $label-Name ($nameTerm) fehlt.", $base);
            }

            if ($this->node($xpath, $base . '/cac:PostalAddress', $root) === null) {
                $messages[] = new ValidationMessage(ValidationSeverity::ERROR, $addressRule, "Die $label-Anschrift fehlt.", $base . '/cac:PostalAddress');
            }

            if ($this->text($xpath, $base . '/cac:PostalAddress/cac:Country/cbc:IdentificationCode', $root) === null) {
                $messages[] = new ValidationMessage(ValidationSeverity::ERROR, $countryRule, "Der Ländercode der $label-Anschrift fehlt.", $base . '/cac:PostalAddress/cac:Country');
            }

            $endpoint = $this->node($xpath, $base . '/cbc:EndpointID', $root);
            if ($endpoint instanceof DOMElement && $endpoint->getAttribute('schemeID') === '') {
                $messages[] = new ValidationMessage(
                    ValidationSeverity::ERROR,
                    $endpointRule,
                    "Die elektronische Adresse des $label ($endpointTerm) muss eine Schemakennung (EAS) tragen.",
                    $base . '/cbc:EndpointID'
                );
            }
        }

        return $messages;
    }

    /**
     * EN 16931: Summen und Positionen (BR-12 bis BR-16) samt Rechenregeln.
     *
     * @return list<ValidationMessage>
     */
    private function checkTotals(DOMXPath $xpath, DOMElement $root, string $lineElement): array {
        $messages = [];

        $totals = [
            ['BR-12', 'cac:LegalMonetaryTotal/cbc:LineExtensionAmount', 'Die Summe der Positionsbeträge (BT-106) fehlt.'],
            ['BR-13', 'cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount', 'Der Gesamtbetrag ohne Umsatzsteuer (BT-109) fehlt.'],
            ['BR-14', 'cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount', 'Der Gesamtbetrag mit Umsatzsteuer (BT-112) fehlt.'],
            ['BR-15', 'cac:LegalMonetaryTotal/cbc:PayableAmount', 'Der Zahlbetrag (BT-115) fehlt.'],
        ];

        foreach ($totals as [$code, $expression, $text]) {
            if ($this->text($xpath, $expression, $root) === null) {
                $messages[] = new ValidationMessage(ValidationSeverity::ERROR, $code, $text, $expression);
            }
        }

        $lines = $xpath->query($lineElement, $root);
        if ($lines === false || $lines->length === 0) {
            $messages[] = new ValidationMessage(ValidationSeverity::ERROR, 'BR-16', 'Die Rechnung muss mindestens eine Position enthalten.', $lineElement);

            return $messages;
        }

        return array_merge(
            $messages,
            $this->checkAmounts($xpath, $root, $lineElement),
            $this->checkSums($xpath, $root, $lineElement),
            $this->checkTaxBreakdown($xpath, $root, $lineElement)
        );
    }

    /**
     * Beträge und Sätze, die keine Dezimalzahl nach xs:decimal sind ("100,00"),
     * und Beträge, die fehlen: Mit ihnen lässt sich keine Summe prüfen.
     *
     * @return list<ValidationMessage>
     */
    private function checkAmounts(DOMXPath $xpath, DOMElement $root, string $lineElement): array {
        $messages = [];
        foreach ([
            'cac:LegalMonetaryTotal/cbc:*',
            'cac:AllowanceCharge/cbc:Amount',
            'cac:AllowanceCharge/cac:TaxCategory/cbc:Percent',
            'cac:TaxTotal/cbc:TaxAmount',
            'cac:TaxTotal/cac:TaxSubtotal/cbc:TaxableAmount',
            'cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount',
            'cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:Percent',
            "{$lineElement}/cbc:LineExtensionAmount",
            "{$lineElement}/cac:Item/cac:ClassifiedTaxCategory/cbc:Percent",
        ] as $expression) {
            foreach ($this->elements($xpath, $expression, $root) as $element) {
                if ($this->toDecimal($element->textContent) === null) {
                    $messages[] = self::error('TK-PEPPOL-AMOUNT', "{$element->nodeName} ist keine Dezimalzahl mit Punkt.", $expression);
                }
            }
        }

        foreach ([
            ['BR-24', $lineElement, 'cbc:LineExtensionAmount', 'Einer Position fehlt der Nettobetrag (BT-131).'],
            ['BR-45', 'cac:TaxTotal/cac:TaxSubtotal', 'cbc:TaxableAmount', 'Einer Steueraufschlüsselung fehlt der Nettobetrag (BT-116).'],
            ['BR-46', 'cac:TaxTotal/cac:TaxSubtotal', 'cbc:TaxAmount', 'Einer Steueraufschlüsselung fehlt der Steuerbetrag (BT-117).'],
        ] as [$code, $parent, $child, $text]) {
            if ($this->node($xpath, "{$parent}[not({$child})]", $root) !== null) {
                $messages[] = self::error($code, $text, "{$parent}/{$child}");
            }
        }

        return $messages;
    }

    /**
     * Summen des Belegs (BR-CO-10 bis BR-CO-16). Wie im Schematron gilt nach dem
     * Runden auf zwei Stellen der genaue Betrag, ohne Toleranz.
     *
     * @return list<ValidationMessage>
     */
    private function checkSums(DOMXPath $xpath, DOMElement $root, string $lineElement): array {
        $total = fn (string $name): ?Decimal => $this->decimal($xpath, "cac:LegalMonetaryTotal/cbc:{$name}", $root);
        $none = Decimal::zero();
        $messages = [];
        $check = static function (string $code, string $text, ?Decimal $stated, ?Decimal $expected, string $element) use (&$messages): void {
            if ($stated !== null && $expected !== null && !$stated->equals(self::rounded($expected))) {
                $messages[] = self::error($code, sprintf($text, $stated->getValue(), self::rounded($expected)->getValue()), $element);
            }
        };

        $lines = $total('LineExtensionAmount');
        $check(
            'BR-CO-10',
            'Die Summe der Positionsbeträge (BT-106) ist %s, die Positionen ergeben %s.',
            $lines,
            $this->sum($xpath, "{$lineElement}/cbc:LineExtensionAmount", $root),
            'cac:LegalMonetaryTotal/cbc:LineExtensionAmount'
        );

        foreach ([
            ['BR-CO-11', 'AllowanceTotalAmount', 'false', 'Die Summe der Nachlässe (BT-107) ist %s, die Nachlässe ergeben %s.'],
            ['BR-CO-12', 'ChargeTotalAmount', 'true', 'Die Summe der Zuschläge (BT-108) ist %s, die Zuschläge ergeben %s.'],
        ] as [$code, $name, $indicator, $text]) {
            $path = self::allowanceCharges($indicator);
            $stated = $total($name);
            if ($stated === null && $this->node($xpath, "cac:LegalMonetaryTotal/cbc:{$name}", $root) === null) {
                // Ohne Summe darf es auch keinen Nachlass oder Zuschlag geben.
                $stated = $this->node($xpath, $path, $root) === null ? null : $none;
            }
            $check($code, $text, $stated, $this->sum($xpath, "{$path}/cbc:Amount", $root), "cac:LegalMonetaryTotal/cbc:{$name}");
        }

        $net = $total('TaxExclusiveAmount');
        $check(
            'BR-CO-13',
            'Der Gesamtbetrag ohne Umsatzsteuer (BT-109) ist %s, aus Positionen, Nachlässen und Zuschlägen ergibt sich %s.',
            $net,
            $lines?->plus($total('ChargeTotalAmount') ?? $none)->minus($total('AllowanceTotalAmount') ?? $none),
            'cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'
        );

        foreach ($this->elements($xpath, 'cac:TaxTotal[cac:TaxSubtotal]', $root) as $taxTotal) {
            $check(
                'BR-CO-14',
                'Der Steuerbetrag (BT-110) ist %s, die Aufschlüsselung ergibt %s.',
                $this->decimal($xpath, 'cbc:TaxAmount', $taxTotal),
                $this->sum($xpath, 'cac:TaxSubtotal/cbc:TaxAmount', $taxTotal),
                'cac:TaxTotal/cbc:TaxAmount'
            );
        }

        // Ein zweites cac:TaxTotal trägt die Steuer in Buchwährung (BT-111) und zählt hier nicht.
        $currency = $this->text($xpath, 'cbc:DocumentCurrencyCode', $root);
        $gross = $total('TaxInclusiveAmount');
        if ($currency !== null) {
            $taxAmounts = array_filter(
                $this->elements($xpath, 'cac:TaxTotal/cbc:TaxAmount', $root),
                static fn (DOMElement $amount): bool => $amount->getAttribute('currencyID') === $currency
            );
            if (count($taxAmounts) !== 1) {
                $messages[] = self::error(
                    'BR-CO-15',
                    sprintf('Es muss genau einen Steuerbetrag in der Belegwährung (BT-110) geben, gefunden: %d.', count($taxAmounts)),
                    'cac:TaxTotal/cbc:TaxAmount'
                );
            } else {
                $tax = $this->toDecimal(reset($taxAmounts)->textContent);
                $check(
                    'BR-CO-15',
                    'Der Gesamtbetrag mit Umsatzsteuer (BT-112) ist %s, aus Nettobetrag und Steuerbetrag ergibt sich %s.',
                    $gross,
                    $tax !== null ? $net?->plus($tax) : null,
                    'cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount'
                );
            }
        }

        // Die Extension XRechnung rechnet Zahlungen für Dritte ein (BR-DEX-09), BR-CO-16 gilt dort nicht.
        if (!str_contains((string) $this->text($xpath, 'cbc:CustomizationID', $root), self::XRECHNUNG_EXTENSION)) {
            $check(
                'BR-CO-16',
                'Der Zahlbetrag (BT-115) ist %s, aus Gesamtbetrag, Anzahlung und Rundung ergibt sich %s.',
                $total('PayableAmount'),
                $gross?->minus($total('PrepaidAmount') ?? $none)->plus($total('PayableRoundingAmount') ?? $none),
                'cac:LegalMonetaryTotal/cbc:PayableAmount'
            );
        }

        return $messages;
    }

    /**
     * Steueraufschlüsselung (BR-CO-17, je Kategorie die Regeln 01, 08 und 09).
     * Bei Kategorien mit Satz lässt EN 16931 weniger als eine Währungseinheit
     * Abweichung zu; ohne Satz gilt der genaue Betrag und keine Steuer.
     *
     * @return list<ValidationMessage>
     */
    private function checkTaxBreakdown(DOMXPath $xpath, DOMElement $root, string $lineElement): array {
        $messages = [];
        $one = Decimal::one();
        $used = [];
        foreach ([
            'BR-CL-18' => "{$lineElement}/cac:Item/cac:ClassifiedTaxCategory/cbc:ID",
            'BR-CL-17' => 'cac:AllowanceCharge/cac:TaxCategory/cbc:ID | cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:ID',
        ] as $code => $expression) {
            foreach ($this->elements($xpath, $expression, $root) as $element) {
                $category = trim($element->textContent);
                if (TaxCategory::tryFrom($category) === null) {
                    $messages[] = self::error($code, "Die Steuerkategorie \"{$category}\" steht nicht in der Codeliste.", $expression);
                }
                $used[$category] = true;
            }
        }

        $subtotals = [];
        foreach ($this->elements($xpath, 'cac:TaxTotal/cac:TaxSubtotal', $root) as $subtotal) {
            $category = (string) $this->text($xpath, 'cac:TaxCategory/cbc:ID', $subtotal);
            $percent = $this->decimal($xpath, 'cac:TaxCategory/cbc:Percent', $subtotal);
            $taxable = $this->decimal($xpath, 'cbc:TaxableAmount', $subtotal);
            $tax = $this->decimal($xpath, 'cbc:TaxAmount', $subtotal);
            $subtotals[$category] = ($subtotals[$category] ?? 0) + 1;

            if ($taxable !== null && $tax !== null) {
                $fits = $percent === null || $percent->withScale(0)->isZero()
                    ? $tax->withScale(0)->isZero()
                    : $tax->abs()->minus(self::rounded($taxable->abs()->times($percent)->times(Decimal::of('0.01'))))->abs()->lessThan($one);
                if (!$fits) {
                    $messages[] = self::error(
                        'BR-CO-17',
                        sprintf('Der Steuerbetrag %s passt nicht zu Nettobetrag %s und Satz %s (Kategorie %s).', $tax->getValue(), $taxable->getValue(), $percent?->getValue() ?? '-', $category),
                        'cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount'
                    );
                }
            }

            $rule = self::CATEGORY_RULES[$category] ?? null;
            if ($rule === null) {
                continue;
            }
            $rated = in_array($category, self::RATED_CATEGORIES, true);
            if (!$rated && $tax !== null && !$tax->isZero()) {
                $messages[] = self::error("{$rule}-09", "Die Kategorie {$category} trägt keine Steuer, ausgewiesen ist {$tax->getValue()}.", 'cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount');
            }

            $base = $this->taxableAmount($xpath, $root, $lineElement, $category, $rated ? $percent : null);
            if ($taxable !== null && $base !== null && !($rated ? $taxable->minus($base)->abs()->lessThan($one) : $taxable->equals($base))) {
                $messages[] = self::error(
                    "{$rule}-08",
                    sprintf('Der Nettobetrag der Kategorie %s ist %s, Positionen, Nachlässe und Zuschläge ergeben %s.', $category, $taxable->getValue(), $base->getValue()),
                    'cac:TaxTotal/cac:TaxSubtotal/cbc:TaxableAmount'
                );
            }
        }

        foreach (array_intersect_key(self::CATEGORY_RULES, $used) as $category => $rule) {
            $count = $subtotals[$category] ?? 0;
            if ($count === 0 || ($count > 1 && !in_array($category, self::RATED_CATEGORIES, true))) {
                $messages[] = self::error("{$rule}-01", "Die Steueraufschlüsselung muss die Kategorie {$category} einmal enthalten, gefunden: {$count}.", 'cac:TaxTotal/cac:TaxSubtotal');
            }
        }

        return $messages;
    }

    /** Nettobetrag einer Kategorie aus Positionen, Zuschlägen und Nachlässen; mit Satz nur dieser. */
    private function taxableAmount(DOMXPath $xpath, DOMElement $root, string $lineElement, string $category, ?Decimal $percent): ?Decimal {
        $condition = "normalize-space(cbc:ID)='{$category}'" . ($percent !== null ? " and number(translate(cbc:Percent,'+',''))={$percent->getValue()}" : '');
        $lines = $this->sum($xpath, "{$lineElement}[cac:Item/cac:ClassifiedTaxCategory[{$condition}]]/cbc:LineExtensionAmount", $root);
        $charges = $this->sum($xpath, self::allowanceCharges('true') . "[cac:TaxCategory[{$condition}]]/cbc:Amount", $root);
        $allowances = $this->sum($xpath, self::allowanceCharges('false') . "[cac:TaxCategory[{$condition}]]/cbc:Amount", $root);

        return $charges === null || $allowances === null ? null : $lines?->plus($charges)->minus($allowances);
    }

    /** Nachlässe ('false') oder Zuschläge ('true') auf Belegebene; xs:boolean kennt auch 0 und 1. */
    private static function allowanceCharges(string $indicator): string {
        $digit = $indicator === 'true' ? '1' : '0';

        return "cac:AllowanceCharge[normalize-space(cbc:ChargeIndicator)='{$indicator}' or normalize-space(cbc:ChargeIndicator)='{$digit}']";
    }

    /**
     * Codelisten für Rechnungsart (BR-CL-01) und Währung (BR-CL-03, BR-CL-04).
     *
     * @return list<ValidationMessage>
     */
    private function checkCodeLists(DOMXPath $xpath, DOMElement $root, bool $isCreditNote): array {
        $messages = [];
        [$element, $types] = $isCreditNote ? ['cbc:CreditNoteTypeCode', self::CREDIT_NOTE_TYPES] : ['cbc:InvoiceTypeCode', self::INVOICE_TYPES];
        $type = $this->text($xpath, $element, $root);
        if ($type !== null && !in_array($type, explode(' ', $types), true)) {
            $messages[] = self::error('BR-CL-01', "Der Rechnungstyp-Code \"{$type}\" (BT-3) steht nicht in der Codeliste.", $element);
        }

        $currencies = explode(' ', self::CURRENCIES);
        $currency = $this->text($xpath, 'cbc:DocumentCurrencyCode', $root);
        if ($currency !== null && !in_array($currency, $currencies, true)) {
            $messages[] = self::error('BR-CL-04', "Der Währungscode \"{$currency}\" (BT-5) steht nicht in ISO 4217.", 'cbc:DocumentCurrencyCode');
        }

        $attributes = $xpath->query('.//@currencyID', $root);
        $unknown = [];
        foreach ($attributes === false ? [] : $attributes as $attribute) {
            $unknown[] = trim((string) $attribute->nodeValue);
        }
        foreach (array_diff(array_unique($unknown), $currencies) as $code) {
            $messages[] = self::error('BR-CL-03', "Der Währungscode \"{$code}\" eines Betrags steht nicht in ISO 4217.", '@currencyID');
        }

        return $messages;
    }

    /**
     * Peppol-Zusatzregeln (PEPPOL-EN16931-R001/R003/R004/R010/R020/R053).
     *
     * @return list<ValidationMessage>
     */
    private function checkPeppolRules(DOMXPath $xpath, DOMElement $root): array {
        $messages = [];

        if ($this->text($xpath, 'cbc:ProfileID', $root) === null) {
            $messages[] = new ValidationMessage(
                ValidationSeverity::ERROR,
                'PEPPOL-EN16931-R001',
                'Der Geschäftsprozess (cbc:ProfileID) muss angegeben werden.',
                'cbc:ProfileID'
            );
        }

        if ($this->text($xpath, 'cbc:BuyerReference', $root) === null
            && $this->text($xpath, 'cac:OrderReference/cbc:ID', $root) === null) {
            $messages[] = new ValidationMessage(
                ValidationSeverity::ERROR,
                'PEPPOL-EN16931-R003',
                'Es muss eine Käuferreferenz (BT-10) oder eine Bestellreferenz (BT-13) angegeben werden.',
                'cbc:BuyerReference'
            );
        }

        $customizationId = $this->text($xpath, 'cbc:CustomizationID', $root);
        if ($customizationId !== null && !str_starts_with($customizationId, self::CUSTOMIZATION_PREFIX)) {
            $messages[] = new ValidationMessage(
                ValidationSeverity::ERROR,
                'PEPPOL-EN16931-R004',
                'Die Spezifikationskennung muss mit "' . self::CUSTOMIZATION_PREFIX . '" beginnen, gefunden: "' . $customizationId . '".',
                'cbc:CustomizationID'
            );
        }

        $endpoints = [
            ['PEPPOL-EN16931-R020', 'cac:AccountingSupplierParty/cac:Party/cbc:EndpointID', 'Die elektronische Adresse des Verkäufers (BT-34) muss angegeben werden.'],
            ['PEPPOL-EN16931-R010', 'cac:AccountingCustomerParty/cac:Party/cbc:EndpointID', 'Die elektronische Adresse des Käufers (BT-49) muss angegeben werden.'],
        ];

        foreach ($endpoints as [$code, $expression, $text]) {
            if ($this->text($xpath, $expression, $root) === null) {
                $messages[] = new ValidationMessage(ValidationSeverity::ERROR, $code, $text, $expression);
            }
        }

        $taxTotals = $xpath->query('cac:TaxTotal[cac:TaxSubtotal]', $root);
        if ($taxTotals !== false && $taxTotals->length !== 1) {
            $messages[] = new ValidationMessage(
                ValidationSeverity::ERROR,
                'PEPPOL-EN16931-R053',
                sprintf('Es muss genau eine Steueraufstellung mit cac:TaxSubtotal geben, gefunden: %d.', $taxTotals->length),
                'cac:TaxTotal'
            );
        }

        return $messages;
    }

    /**
     * Eingebettete Unterlagen (BG-24): MIME-Code aus der Peppol-Liste
     * (PEPPOL-EN16931-CL001) und bei Verkäufer und Käufer in Deutschland
     * eindeutige Dateinamen ohne Rücksicht auf die Schreibweise (DE-R-022).
     *
     * @return list<ValidationMessage>
     */
    private function checkAttachments(DOMXPath $xpath, DOMElement $root): array {
        $binaries = $xpath->query('cac:AdditionalDocumentReference/cac:Attachment/cbc:EmbeddedDocumentBinaryObject', $root);
        if ($binaries === false || $binaries->length === 0) {
            return [];
        }

        $allowed = array_map(
            static fn (AttachmentMimeCode $code): string => $code->value,
            AttachmentMimeCode::allowedFor(ERechnungProfile::EN16931)
        );
        $german = $this->text($xpath, 'cac:AccountingSupplierParty/cac:Party/cac:PostalAddress/cac:Country/cbc:IdentificationCode', $root) === 'DE'
            && $this->text($xpath, 'cac:AccountingCustomerParty/cac:Party/cac:PostalAddress/cac:Country/cbc:IdentificationCode', $root) === 'DE';

        $messages = [];
        $filenames = [];
        foreach ($binaries as $binary) {
            if (!$binary instanceof DOMElement) {
                continue;
            }

            $mime = $binary->getAttribute('mimeCode');
            if (!in_array($mime, $allowed, true)) {
                $messages[] = new ValidationMessage(
                    ValidationSeverity::ERROR,
                    'PEPPOL-EN16931-CL001',
                    sprintf('MIME-Code "%s" eines Anhangs ist nicht zulässig; erlaubt: %s.', $mime, implode(', ', $allowed)),
                    'cbc:EmbeddedDocumentBinaryObject/@mimeCode'
                );
            }

            $filename = $binary->getAttribute('filename');
            $key = mb_strtolower($filename);
            if ($german && $filename !== '' && isset($filenames[$key])) {
                $messages[] = new ValidationMessage(
                    ValidationSeverity::ERROR,
                    'DE-R-022',
                    sprintf('Der Dateiname "%s" eines Anhangs ist nicht eindeutig (Groß-/Kleinschreibung zählt nicht).', $filename),
                    'cbc:EmbeddedDocumentBinaryObject/@filename'
                );
            }
            $filenames[$key] = true;
        }

        return $messages;
    }

    /**
     * @param ValidationMessage[] $messages
     */
    private function hasErrors(array $messages): bool {
        foreach ($messages as $message) {
            if ($message->isError()) {
                return true;
            }
        }

        return false;
    }

    private function load(string $xml): DOMDocument {
        try {
            return XmlLoader::load($xml);
        } catch (MalformedXmlException $e) {
            throw new InvalidArgumentException($e->getCode() === MalformedXmlException::DOCUMENT_TYPE
                ? 'Das Dokument trägt eine Dokumenttypdeklaration (DOCTYPE).'
                : 'Das Dokument konnte nicht als XML geladen werden.', previous: $e);
        }
    }

    private function node(DOMXPath $xpath, string $expression, DOMNode $context): ?DOMNode {
        $nodes = $xpath->query($expression, $context);
        if ($nodes === false) {
            return null;
        }

        $node = $nodes->item(0);

        return $node instanceof DOMNode ? $node : null;
    }

    private function text(DOMXPath $xpath, string $expression, DOMNode $context): ?string {
        $node = $this->node($xpath, $expression, $context);
        if ($node === null) {
            return null;
        }

        $value = trim($node->textContent);

        return $value === '' ? null : $value;
    }

    /** @return list<DOMElement> */
    private function elements(DOMXPath $xpath, string $expression, DOMNode $context): array {
        $nodes = $xpath->query($expression, $context);

        return array_values(array_filter(
            $nodes === false ? [] : iterator_to_array($nodes, false),
            static fn (mixed $node): bool => $node instanceof DOMElement
        ));
    }

    private function decimal(DOMXPath $xpath, string $expression, DOMNode $context): ?Decimal {
        return $this->toDecimal($this->node($xpath, $expression, $context)->textContent ?? '');
    }

    /** Dezimalzahl nach xs:decimal; "100,00" ist keine und darf auch nicht gedeutet werden. */
    private function toDecimal(string $text): ?Decimal {
        $text = trim($text);

        return preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/D', $text) === 1 ? Decimal::ofNullable($text) : null;
    }

    /** Summe der gefundenen Beträge; null, wenn einer davon nicht lesbar ist. */
    private function sum(DOMXPath $xpath, string $expression, DOMNode $context): ?Decimal {
        $sum = Decimal::zero();
        foreach ($this->elements($xpath, $expression, $context) as $element) {
            $amount = $this->toDecimal($element->textContent);
            if ($amount === null) {
                return null;
            }
            $sum = $sum->plus($amount);
        }

        return $sum;
    }

    /** Zwei Nachkommastellen, eine Hälfte immer nach oben (round() in XPath). */
    private static function rounded(Decimal $amount): Decimal {
        return $amount->withScale(2, $amount->isNegative() ? RoundingMode::HalfDown : RoundingMode::HalfUp);
    }

    private static function error(string $code, string $text, string $location): ValidationMessage {
        return new ValidationMessage(ValidationSeverity::ERROR, $code, $text, $location);
    }
}

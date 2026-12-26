<?php
/*
 * Created on   : Sat Jan 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : InvoiceHtmlGenerator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use CommonToolkit\Entities\HTML\{Document as HtmlDocument, Element};
use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\{AllowanceCharge, Document, InvoiceLine, LeitwegId, PostalAddress, TaxSubtotal};
use ERechnungToolkit\Enums\{NoteSubjectCode, TaxCategory};
use ERechnungToolkit\Helper\DecimalText;

/**
 * Generator für HTML-Darstellung von E-Rechnungen.
 *
 * Nutzt das CommonToolkit HTML Document für strukturierte HTML-Erzeugung.
 *
 * Beispiel:
 * ```php
 * $generator = new InvoiceHtmlGenerator();
 * $html = $generator->generate($invoice);
 * ```
 */
final class InvoiceHtmlGenerator {
    /**
     * Generiert ein vollständiges HTML-Dokument für eine E-Rechnung.
     */
    public function generate(Document $invoice, bool $pretty = true): string {
        $invoiceTypeLabel = $invoice->getInvoiceType()->label();
        $title = "{$invoiceTypeLabel} {$invoice->getId()}";

        $htmlDoc = new HtmlDocument($title, 'de', 'UTF-8');
        $htmlDoc = $htmlDoc->withStyle($this->createStyleElement());
        $htmlDoc = $this->addBodyContent($htmlDoc, $invoice);

        return $htmlDoc->render($pretty);
    }

    /**
     * Generiert nur den Body-Inhalt als HTML-String (für Embedding).
     */
    public function generateBodyContent(Document $invoice, bool $pretty = true): string {
        $elements = $this->createBodyElements($invoice);
        $html = '';
        foreach ($elements as $element) {
            $html .= $element->render($pretty);
        }
        return $html;
    }

    /**
     * Erstellt das Style-Element mit allen CSS-Regeln.
     */
    private function createStyleElement(): Element {
        $css = <<<'CSS'
@page { 
    size: A4; 
    margin: 5mm 20mm 25mm 20mm;
}
* { margin: 0; padding: 0; box-sizing: border-box; }
body { 
    font-family: Arial, sans-serif; 
    font-size: 9pt; 
    line-height: 150%;
    color: #333;
    margin: 0 auto;
    padding: 5mm 5mm 5mm 20mm;
}

/* Tabellen-Grundlagen */
table { border-collapse: collapse; width: 100%; }
td, th { vertical-align: top; }

/* Kopfbereich - Absender rechtsbündig */
.header-section { margin-bottom: 20pt; }
.sender-block { text-align: right; font-size: 9pt; line-height: 160%; }
.sender-block .company-name { font-size: 14pt; font-weight: bold; margin-bottom: 20pt; }

/* Hauptbereich - Adresse links, Rechnung rechts auf gleicher Höhe */
.main-section { margin-bottom: 50pt; }
.main-section td { padding: 0; }
.main-section .left-col { width: 55%; }
.main-section .right-col { width: 45%; text-align: right; vertical-align: top; }
.invoice-title { font-size: 22pt; font-weight: bold; color: #595959; text-transform: uppercase; margin-bottom: 8pt; }
.invoice-meta { font-size: 10pt; line-height: 180%; }

/* Absenderzeile klein über Empfänger */
.sender-line { font-size: 7pt; color: #666; border-bottom: 1px solid #999; padding-bottom: 2pt; margin-bottom: 8pt; display: inline-block; }

/* Empfängeradresse */
.address-block { font-size: 10pt; line-height: 170%; }

/* Kommentar-Box */
.comment-box { 
    padding: 12pt 0; 
    margin-bottom: 20pt;
    border-top: 1px solid #ddd;
    border-bottom: 1px solid #ddd;
}
.comment-box .section-label { margin-bottom: 8pt; font-weight: bold; font-size: 9pt; color: #666; }

/* Meta-Zeile */
.meta-section { margin-bottom: 25pt; }
.meta-section table { width: 100%; }
.meta-section th { 
    text-align: left; 
    font-size: 8pt; 
    font-weight: normal;
    color: #666;
    padding: 0 15pt 3pt 0;
    border-bottom: 1px solid #ddd;
}
.meta-section td { 
    font-size: 9pt;
    font-weight: bold;
    padding: 8pt 15pt 0 0;
}

/* Positionstabelle */
.lines-section { margin-bottom: 20pt; }
.lines-table { width: 100%; }
.lines-table th { 
    text-align: left; 
    font-size: 8pt; 
    font-weight: bold;
    color: #666;
    text-transform: uppercase;
    padding: 8pt 10pt 8pt 0;
    border-bottom: 2px solid #333;
}
.lines-table th.right { text-align: right; padding-right: 0; }
.lines-table td { 
    padding: 6pt 10pt 6pt 0;
    border-bottom: 1px solid #eee;
    font-size: 9pt;
}
.lines-table td.qty { text-align: left; }
.lines-table td.amount { text-align: right; padding-right: 0; }
.lines-table tr:last-child td { border-bottom: 2px solid #333; }

/* Summenbereich - rechtsbündig zur Tabelle */
.totals-section { margin-bottom: 30pt; }
.totals-table { width: 100%; }
.totals-table td { padding: 6pt 0; font-size: 9pt; }
.totals-table td.spacer { width: 50%; }
.totals-table td.label { text-align: right; padding-right: 0; }
.totals-table td.value { text-align: right; width: 16%; }
.totals-table tr.total td { 
    font-weight: bold; 
    font-size: 11pt; 
    padding-top: 10pt;
    border-top: 1px solid #333;
}

/* Zahlungshinweise */
.payment-section { margin-bottom: 25pt; }
.payment-section p { font-size: 9pt; line-height: 160%; margin-bottom: 5pt; }

/* Lieferadresse */
.delivery-section { margin-bottom: 20pt; }
.section-label { font-weight: bold; font-size: 9pt; color: #666; margin-bottom: 5pt; }

/* E-Rechnungs-Hinweis am Ende */
.zugferd-note {
    text-align: center;
    font-size: 7pt;
    color: #666;
    padding-top: 35pt;
    border-top: 1px solid #ddd;
}
CSS;

        return new Element('style', $css);
    }

    /**
     * Fügt den Body-Inhalt zum HTML-Dokument hinzu.
     */
    private function addBodyContent(HtmlDocument $htmlDoc, Document $invoice): HtmlDocument {
        foreach ($this->createBodyElements($invoice) as $element) {
            $htmlDoc = $htmlDoc->withBodyElement($element);
        }
        return $htmlDoc;
    }

    /**
     * Erstellt alle Body-Elemente für die Rechnung.
     *
     * @return Element[]
     */
    private function createBodyElements(Document $invoice): array {
        $elements = [];

        // Header mit Absenderdaten
        $elements[] = $this->createHeaderSection($invoice);

        // Hauptbereich: Empfänger links, Rechnungstitel rechts
        $elements[] = $this->createMainSection($invoice);

        // Meta-Informationen (Kundennr., Bestellnr., etc.)
        $elements[] = $this->createMetaSection($invoice);

        // Rechnungspositionen
        $elements[] = $this->createLinesSection($invoice);

        // Summen
        $elements[] = $this->createTotalsSection($invoice);

        // Kommentare/Hinweise
        $commentBox = $this->createCommentBox($invoice);
        if ($commentBox !== null) {
            $elements[] = $commentBox;
        }

        // Lieferadresse
        $deliverySection = $this->createDeliverySection($invoice);
        if ($deliverySection !== null) {
            $elements[] = $deliverySection;
        }

        // Zahlungsinformationen
        $paymentSection = $this->createPaymentSection($invoice);
        if ($paymentSection !== null) {
            $elements[] = $paymentSection;
        }

        // ZUGFeRD-Hinweis
        $elements[] = $this->createZugferdNote();

        return $elements;
    }

    /**
     * Erstellt den Header-Bereich mit Absenderdaten.
     */
    private function createHeaderSection(Document $invoice): Element {
        $seller = $invoice->getSeller();
        $sellerAddress = $seller->getPostalAddress();

        $sellerPhone = trim((string) $seller->getContactPhone());
        $sellerEmail = trim((string) $seller->getContactEmail());

        // Container
        $container = Element::withAttributes('div', ['style' => 'text-align: right; font-size: 9pt; line-height: 150%;']);

        // Firmenname
        $container = $container->withChild(
            Element::create('div', $seller->getName())
                ->withStyle('font-size: 14pt; font-weight: bold; margin-bottom: 3pt;')
        );

        // Adresszeilen als einzelne divs
        foreach ($this->formatAddressLines($sellerAddress) as $line) {
            $container = $container->withChild(Element::create('div', $line));
        }

        // Leerzeile
        $container = $container->withChild(Element::create('div', '')->withStyle('height: 10pt;'));

        // Kontakt: nur, was angegeben ist
        if ($sellerPhone !== '') {
            $container = $container->withChild(Element::create('div', "Tel: {$sellerPhone}"));
        }
        if ($sellerEmail !== '') {
            $container = $container->withChild(Element::create('div', "E-Mail: {$sellerEmail}"));
        }

        return $container;
    }

    /**
     * Erstellt den Hauptbereich mit Empfänger und Rechnungstitel.
     */
    private function createMainSection(Document $invoice): Element {
        $seller = $invoice->getSeller();
        $buyer = $invoice->getBuyer();
        $sellerAddress = $seller->getPostalAddress();
        $buyerAddress = $buyer->getPostalAddress();

        $invoiceTypeLabel = $invoice->getInvoiceType()->label();
        $issueDate = $invoice->getIssueDate()->format('d.m.Y');
        $dueDate = $invoice->getDueDate()?->format('d.m.Y') ?? '-';

        // Absenderzeile für Fensterkuvert
        $sellerOneLine = $this->formatAddressOneLine($seller->getName(), $sellerAddress);

        // Linke Spalte: Empfängeradresse
        $leftContent = Element::create('div', $sellerOneLine)->withClass('sender-line');

        // Adressblock aufbauen
        $addressBlock = Element::withAttributes('div', ['class' => 'address-block']);
        $addressBlock = $addressBlock->withChild(Element::create('strong', $buyer->getName()));
        foreach ($this->formatAddressLines($buyerAddress) as $line) {
            $addressBlock = $addressBlock->withChild(Element::create('div', $line));
        }

        $leftCell = Element::withChildren('td', [$leftContent, $addressBlock])
            ->withStyle('width: 55%; vertical-align: top;');

        // Rechte Spalte: Rechnungstitel und Meta
        $titleDiv = Element::create('div', $invoiceTypeLabel)
            ->withStyle('font-size: 22pt; font-weight: bold; color: #595959; text-transform: uppercase; margin-bottom: 8pt; margin-top: 20pt;');

        // Meta-Block
        $metaBlock = Element::withAttributes('div', ['style' => 'font-size: 10pt; line-height: 180%;']);
        $metaBlock = $metaBlock->withChild(
            Element::withChildren('div', [
                Element::create('strong', "Nr. {$invoice->getId()}"),
            ])
        );
        $metaBlock = $metaBlock->withChild(Element::create('div', "Datum: {$issueDate}"));
        $metaBlock = $metaBlock->withChild(Element::create('div', "Fällig: {$dueDate}"));

        $rightCell = Element::withChildren('td', [$titleDiv, $metaBlock])
            ->withStyle('width: 45%; text-align: right; vertical-align: top;');

        $row = Element::withChildren('tr', [$leftCell, $rightCell]);
        return Element::withChildren('table', [$row])
            ->withStyle('width: 100%; margin-bottom: 40pt;');
    }

    /**
     * Erstellt den Meta-Bereich: nur Angaben, die die Rechnung trägt, jede
     * unter ihrer Bedeutung. Die Käuferreferenz (BT-10) heißt Leitweg-ID nur,
     * wenn sie eine ist; die eigene USt-IdNr. bzw. Steuernummer und das
     * Leistungsdatum gehören nach § 14 Abs. 4 UStG auf jede Rechnung.
     */
    private function createMetaSection(Document $invoice): Element {
        $seller = $invoice->getSeller();
        $buyer = $invoice->getBuyer();

        $paymentTermsShort = 'Fällig bei Erhalt';
        if ($invoice->getDueDate()) {
            $days = $invoice->getIssueDate()->diff($invoice->getDueDate())->days;
            $paymentTermsShort = "{$days} Tage netto";
        }

        $buyerReference = $invoice->getBuyerReference();
        $period = $invoice->getInvoicingPeriod();
        $periodText = $period === null || $period->isEmpty()
            ? null
            : trim(($period->getStart()?->format('d.m.Y') ?? '') . ' - ' . ($period->getEnd()?->format('d.m.Y') ?? ''), ' -');

        /** @var array<string, ?string> $fields Überschrift => Wert; leere entfallen */
        $fields = [
            $buyerReference !== null && LeitwegId::looksLike($buyerReference) ? 'Leitweg-ID' : 'Ihre Referenz' => $buyerReference,
            'Bestell-Nr.' => $invoice->getOrderReference(),
            'Ihre USt-IdNr.' => $buyer->getVatId(),
            $seller->getVatId() !== null && $seller->getVatId() !== '' ? 'Unsere USt-IdNr.' : 'Steuernummer' => $seller->getVatId() !== null && $seller->getVatId() !== ''
                ? $seller->getVatId()
                : $seller->getTaxRegistrationId(),
            $periodText !== null ? 'Leistungszeitraum' : 'Leistungsdatum' => $periodText ?? $invoice->getDeliveryDate()?->format('d.m.Y'),
            'Zahlungsbedingungen' => $paymentTermsShort,
        ];
        $fields = array_filter($fields, static fn (?string $value): bool => $value !== null && trim($value) !== '');

        $headerRow = Element::withChildren('tr', array_map(static fn (string $label): Element => Element::create('th', $label), array_keys($fields)));
        $dataRow = Element::withChildren('tr', array_map(static fn (string $value): Element => Element::create('td', $value), array_values($fields)));

        $table = Element::withChildren('table', [$headerRow, $dataRow]);

        return Element::withChildren('div', [$table])->withClass('meta-section');
    }

    /**
     * Erstellt die Positionstabelle.
     */
    private function createLinesSection(Document $invoice): Element {
        $currency = $invoice->getCurrency()->value;

        // Header
        $headerRow = Element::withChildren('tr', [
            Element::withAttributes('th', ['style' => 'width: 12%;'], 'Menge'),
            Element::withAttributes('th', ['style' => 'width: 50%;'], 'Beschreibung'),
            Element::withAttributes('th', ['style' => 'width: 19%;', 'class' => 'right'], 'Einzelpreis'),
            Element::withAttributes('th', ['style' => 'width: 19%;', 'class' => 'right'], 'Betrag'),
        ]);

        // Positionen
        $rows = [$headerRow];
        foreach ($invoice->getLines() as $line) {
            $rows[] = $this->createLineRow($line, $currency);
        }

        $table = Element::withChildren('table', $rows)->withClass('lines-table');
        return Element::withChildren('div', [$table])->withClass('lines-section');
    }

    /**
     * Erstellt eine Tabellenzeile für eine Rechnungsposition.
     */
    private function createLineRow(InvoiceLine $line, string $currency): Element {
        $quantity = DecimalText::german($line->getQuantity());
        $unit = $line->getUnitAbbreviation();
        $unitPrice = $line->getUnitPrice()->format(false) . ' ' . $currency;
        if ($line->getBaseQuantity() !== null && $line->getBaseQuantity() !== 1.0) {
            $unitPrice .= ' je ' . DecimalText::german($line->getBaseQuantity());
        }
        $netAmount = $line->getNetAmount()->format(false) . ' ' . $currency;

        // Der Betrag enthält Rabatte und Zuschläge der Position; ohne sie passte er nicht zu Menge und Preis.
        $details = array_filter([
            $line->getItemDescription(),
            ...array_map(
                fn (AllowanceCharge $adjustment): string => $this->adjustmentLabel($adjustment) . ': ' . $this->signedAmount($adjustment) . " {$currency}",
                $line->getAllowanceCharges()
            ),
        ], static fn (?string $detail): bool => $detail !== null && $detail !== '');
        $descCell = $this->cellWithDetails($line->getItemName(), $details);

        return Element::withChildren('tr', [
            Element::create('td', "{$quantity} {$unit}")->withClass('qty'),
            $descCell,
            Element::create('td', $unitPrice)->withClass('amount'),
            Element::create('td', $netAmount)->withClass('amount'),
        ]);
    }

    /**
     * Erstellt den Summenbereich.
     */
    private function createTotalsSection(Document $invoice): Element {
        $currency = $invoice->getCurrency()->value;
        $totals = $invoice->getMonetaryTotal();

        $rows = [];

        // Rabatte und Zuschläge auf Belegebene führen von der Positionssumme zur Zwischensumme
        if ($totals !== null && $invoice->getAllowanceCharges() !== []) {
            $rows[] = $this->createTotalRow('Summe der Positionen', $totals->getLineExtensionAmount()->format(false), $currency);
            foreach ($invoice->getAllowanceCharges() as $adjustment) {
                $rows[] = $this->createTotalRow($this->adjustmentLabel($adjustment), $this->signedAmount($adjustment), $currency);
            }
        }

        // Zwischensumme
        $rows[] = $this->createTotalRow('Zwischensumme', $invoice->getNetAmount()->format(false), $currency);

        // Steuern
        $taxTotal = $invoice->getTaxTotal();
        if ($taxTotal !== null) {
            foreach ($taxTotal->getSubtotals() as $subtotal) {
                $rows[] = $this->createTaxRow($subtotal, $currency);
            }
        } else {
            $rows[] = $this->createTotalRow('Mehrwertsteuer', $invoice->getTaxAmount()->format(false), $currency);
        }

        // Gesamtbetrag
        $rows[] = $this->createTotalRow('Gesamtbetrag', $invoice->getGrossAmount()->format(false), $currency)->withClass('total');

        // Vorauszahlung und Rundung führen vom Gesamtbetrag zum Zahlbetrag
        $settlement = $totals === null ? [] : array_filter([
            'Bereits gezahlt' => $totals->getPrepaidAmount()->negated(),
            'Rundung' => $totals->getPayableRoundingAmount(),
        ], static fn (Money $amount): bool => !$amount->isZero());
        foreach ($settlement as $label => $amount) {
            $rows[] = $this->createTotalRow($label, $amount->format(false), $currency);
        }
        if ($totals !== null && ($settlement !== [] || !$totals->getPayableAmount()->equals($totals->getTaxInclusiveAmount()))) {
            $rows[] = $this->createTotalRow('Zahlbetrag', $totals->getPayableAmount()->format(false), $currency)->withClass('total');
        }

        $table = Element::withChildren('table', $rows)->withClass('totals-table');
        return Element::withChildren('div', [$table])->withClass('totals-section');
    }

    /**
     * Erstellt eine Zeile des Summenbereichs.
     *
     * @param list<string> $details kleine Zeilen unter der Bezeichnung
     */
    private function createTotalRow(string $label, string $amount, string $currency, array $details = []): Element {
        return Element::withChildren('tr', [
            Element::create('td')->withClass('spacer'),
            $this->cellWithDetails($label, $details)->withClass('label'),
            Element::create('td', "{$amount} {$currency}")->withClass('value'),
        ]);
    }

    /**
     * Erstellt eine Steuerzeile. Wo keine Steuer anfällt, steht der Grund dabei
     * (BT-120), ohne Text die Steuerkategorie.
     */
    private function createTaxRow(TaxSubtotal $subtotal, string $currency): Element {
        $category = TaxCategory::tryFrom($subtotal->getCategoryCode());
        $reason = StringHelper::trimToNull($subtotal->getExemptionReason())
            ?? ($category?->requiresExemptionReason() === true ? $category->label() : null);

        return $this->createTotalRow(
            'Mehrwertsteuer (' . DecimalText::german($subtotal->getPercent()) . '%)',
            $subtotal->getTaxAmount()->format(false),
            $currency,
            $reason !== null ? [$reason] : []
        );
    }

    /** Bezeichnung eines Rabatts oder Zuschlags samt Prozentsatz. */
    private function adjustmentLabel(AllowanceCharge $adjustment): string {
        $label = StringHelper::trimToNull($adjustment->getReason())
            ?? $adjustment->getReasonCode()?->label()
            ?? ($adjustment->isCharge() ? 'Zuschlag' : 'Rabatt');

        return $adjustment->getPercentage() !== null ? $label . ' (' . DecimalText::german($adjustment->getPercentage()) . ' %)' : $label;
    }

    private function signedAmount(AllowanceCharge $adjustment): string {
        return ($adjustment->isCharge() ? $adjustment->getAmount() : $adjustment->getAmount()->negated())->format(false);
    }

    /**
     * Zelle mit kleinen Zeilen unter dem Haupttext.
     *
     * @param array<string> $details
     */
    private function cellWithDetails(string $text, array $details): Element {
        if ($details === []) {
            return Element::create('td', $text);
        }

        return Element::withChildren('td', [
            Element::create('span', $text),
            ...array_map(
                static fn (string $detail): Element => Element::create('small', $detail)->withStyle('display: block; color: #666;'),
                array_values($details)
            ),
        ]);
    }

    /**
     * Erstellt die Kommentar-Box (falls Notizen vorhanden).
     */
    private function createCommentBox(Document $invoice): ?Element {
        $notes = $invoice->getNotes();
        if (empty($notes)) {
            return null;
        }

        $container = Element::withAttributes('div', ['class' => 'comment-box']);
        $container = $container->withChild(
            Element::create('div', 'Hinweise:')->withClass('section-label')
        );

        // Formatiere Notes mit Subject Code Label als Präfix
        foreach ($notes as $note) {
            $parsed = NoteSubjectCode::parseNote($note);
            $text = $parsed['text'];

            if ($parsed['code'] !== null) {
                $label = $parsed['code']->getLabel();
                $noteDiv = Element::withAttributes('div', []);
                $noteDiv = $noteDiv->withChild(Element::create('strong', "{$label}: "));
                $noteDiv = $noteDiv->withChild(Element::create('span', $text));
                $container = $container->withChild($noteDiv);
            } else {
                $container = $container->withChild(Element::create('div', $text));
            }
        }

        return $container;
    }

    /**
     * Erstellt den Lieferadress-Bereich.
     */
    private function createDeliverySection(Document $invoice): ?Element {
        $deliveryParty = $invoice->getDeliveryParty();
        if ($deliveryParty === null || $deliveryParty->getPostalAddress() === null) {
            return null;
        }

        $address = $deliveryParty->getPostalAddress();

        $container = Element::withAttributes('div', ['class' => 'delivery-section']);
        $container = $container->withChild(
            Element::create('div', 'Lieferadresse:')->withClass('section-label')
        );

        $addressBlock = Element::withAttributes('div', ['class' => 'address-block']);
        if ($deliveryParty->getName() !== '') {
            $addressBlock = $addressBlock->withChild(Element::create('strong', $deliveryParty->getName()));
        }
        foreach ($this->formatAddressLines($address) as $line) {
            $addressBlock = $addressBlock->withChild(Element::create('div', $line));
        }

        $container = $container->withChild($addressBlock);
        return $container;
    }

    /**
     * Erstellt den Zahlungsbereich. Weicht der Zahlungsempfänger vom Verkäufer
     * ab, gehört das Konto ihm.
     */
    private function createPaymentSection(Document $invoice): ?Element {
        $payee = $invoice->getPayee()?->hasBankingInfo() === true ? $invoice->getPayee() : $invoice->getSeller();
        if (!$payee->hasBankingInfo()) {
            return null;
        }

        // Leere BIC und Bank entfallen, statt als "BIC: ()" zu erscheinen
        $text = "{$payee->getName()}, IBAN: {$payee->getIban()}";
        $bic = trim((string) $payee->getBic());
        if ($bic !== '') {
            $text .= ", BIC: {$bic}";
        }
        $bankName = trim((string) $payee->getBankName());
        if ($bankName !== '') {
            $text .= " ({$bankName})";
        }

        $container = Element::withAttributes('div', ['class' => 'payment-section']);

        $paragraph = Element::withAttributes('p', []);
        $paragraph = $paragraph->withChild(Element::create('strong', 'Zahlung: '));
        $paragraph = $paragraph->withChild(Element::create('span', $text));

        $container = $container->withChild($paragraph);
        return $container;
    }

    /**
     * Erstellt den ZUGFeRD-Hinweis.
     */
    private function createZugferdNote(): Element {
        $container = Element::withAttributes('div', ['class' => 'zugferd-note']);
        $container = $container->withChild(Element::create('strong', 'Elektronische Rechnung (ZUGFeRD/Factur-X)'));
        $container = $container->withChild(
            Element::create('span', ' — Diese Rechnung enthält eine maschinenlesbare XML-Datei gemäß EN 16931.')
        );
        return $container;
    }

    /**
     * Formatiert Adresszeilen als Array.
     *
     * @return string[]
     */
    private function formatAddressLines(?PostalAddress $address): array {
        if ($address === null) {
            return [];
        }

        $lines = [];

        if ($street = $address->getStreetName()) {
            $line = $street;
            if ($building = $address->getBuildingNumber()) {
                $line .= ' ' . $building;
            }
            $lines[] = $line;
        }

        if ($postalCode = $address->getPostalCode()) {
            $lines[] = $postalCode . ' ' . ($address->getCity() ?? '');
        } elseif ($city = $address->getCity()) {
            $lines[] = $city;
        }

        if ($country = $address->getCountry()) {
            $lines[] = $country->getLabel();
        }

        return $lines;
    }

    /**
     * Formatiert eine Adresse als einzeilige Zeichenkette.
     */
    private function formatAddressOneLine(string $name, ?PostalAddress $address): string {
        if ($address === null) {
            return $name;
        }

        $parts = [];

        if ($street = $address->getStreetName()) {
            $line = $street;
            if ($building = $address->getBuildingNumber()) {
                $line .= ' ' . $building;
            }
            $parts[] = $line;
        }

        if ($postalCode = $address->getPostalCode()) {
            $parts[] = $postalCode . ' ' . ($address->getCity() ?? '');
        } elseif ($city = $address->getCity()) {
            $parts[] = $city;
        }

        if (empty($parts)) {
            return $name;
        }

        return $name . ' · ' . implode(' · ', $parts);
    }
}

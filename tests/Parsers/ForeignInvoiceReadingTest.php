<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ForeignInvoiceReadingTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Helper\FileSystem\File;
use DateTimeImmutable;
use ERechnungToolkit\Builders\ERechnungDocumentBuilder;
use ERechnungToolkit\Entities\Document;
use ERechnungToolkit\Enums\{InvoiceType, PaymentMeansCode};
use ERechnungToolkit\Parsers\ERechnungParser;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

/**
 * Fremde Rechnungen mit fehlenden, unlesbaren oder unbekannten Angaben: Der
 * Leser liefert den Beleg und sagt dazu, was er nicht übernommen hat.
 */
class ForeignInvoiceReadingTest extends BaseTestCase {
    /** @return array<string, array{string}> */
    public static function syntaxes(): array {
        return ['UBL' => ['ubl'], 'CII' => ['cii']];
    }

    #[DataProvider('syntaxes')]
    public function test_sound_invoice_leaves_no_notice(string $syntax): void {
        [, $notices] = $this->read($syntax);

        $this->assertSame([], $notices);
    }

    /** @return array<string, array{string, string, InvoiceType, bool}> */
    public static function typeCodes(): array {
        $cases = [];
        foreach (['ubl', 'cii'] as $syntax) {
            $cases["{$syntax} Factoring-Gutschrift"] = [$syntax, '396', InvoiceType::FACTORED_CREDIT_NOTE, false];
            $cases["{$syntax} Schlussrechnung Bau"] = [$syntax, '877', InvoiceType::FINAL_CONSTRUCTION_INVOICE, false];
            $cases["{$syntax} Code ohne eigenen Fall"] = [$syntax, '751', InvoiceType::INVOICE, true];
            $cases["{$syntax} kein Code"] = [$syntax, '999', InvoiceType::INVOICE, true];
        }

        return $cases;
    }

    #[DataProvider('typeCodes')]
    public function test_type_code_is_kept(string $syntax, string $code, InvoiceType $type, bool $reported): void {
        // Eine Gutschrift gehört in UBL unter die eigene Wurzel, die der Leser am Code nicht prüft.
        [$document, $notices] = $this->read($syntax, '>380<', ">{$code}<");

        $this->assertSame($type, $document->getInvoiceType());
        $this->assertSame($code, $document->getInvoiceTypeCode());
        $this->assertCount($reported ? 1 : ($syntax === 'ubl' && $type->isCredit() ? 1 : 0), $notices);
        if ($reported) {
            $this->assertStringContainsString('Rechnungsart', $notices[0]);
            $this->assertStringContainsString(">{$code}<", $syntax === 'ubl' ? $document->toUblXml() : $document->toCiiXml());
        }
    }

    public function test_unknown_or_missing_type_of_a_credit_note_stays_a_credit_note(): void {
        foreach (['~<cbc:CreditNoteTypeCode[^>]*>381</cbc:CreditNoteTypeCode>~' => ['', '381'], '>381<' => ['>999<', '999']] as $search => [$replace, $code]) {
            [$document, $notices] = $this->read('ubl', $search, $replace, InvoiceType::CREDIT_NOTE);

            $this->assertSame(InvoiceType::CREDIT_NOTE, $document->getInvoiceType());
            $this->assertSame($code, $document->getInvoiceTypeCode());
            $this->assertCount(1, $notices);
            $this->assertStringContainsString('CreditNote', $document->toUblXml());
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function readableIssueDates(): array {
        return [
            'UBL' => ['ubl', '2026-01-15', '2026-01-15'],
            'UBL mit Zeitzone' => ['ubl', '2026-01-15+01:00', '2026-01-15'],
            'UBL mit Uhrzeit' => ['ubl', '2026-01-15T23:30:00Z', '2026-01-15'],
            'CII' => ['cii', '20260115', '2026-01-15'],
            'CII mit Uhrzeit' => ['cii', '202601152330', '2026-01-15'],
            'CII in ISO-Schreibweise' => ['cii', '2026-01-15', '2026-01-15'],
        ];
    }

    #[DataProvider('readableIssueDates')]
    public function test_issue_date_is_a_calendar_day(string $syntax, string $text, string $expected): void {
        [$document] = $this->read($syntax, $syntax === 'ubl' ? '>2026-03-04<' : '>20260304<', ">{$text}<");

        $this->assertSame("{$expected} 00:00:00", $document->getIssueDate()->format('Y-m-d H:i:s'));
    }

    /** @return array<string, array{string, string}> */
    public static function unusableIssueDates(): array {
        return [
            'UBL leer' => ['ubl', ''],
            'UBL unmöglich' => ['ubl', '2026-02-30'],
            'UBL kein Monat' => ['ubl', '2026-13-45'],
            'UBL Wort' => ['ubl', 'tomorrow'],
            'UBL zweistelliges Jahr' => ['ubl', '26-01-15'],
            'CII leer' => ['cii', ''],
            'CII unmöglich' => ['cii', '20261340'],
            'CII nur Jahr und Monat' => ['cii', '202601'],
        ];
    }

    #[DataProvider('unusableIssueDates')]
    public function test_unusable_issue_date_counts_as_missing(string $syntax, string $text): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($syntax === 'ubl' ? 'cbc:IssueDate' : 'ram:IssueDateTime');

        $this->read($syntax, $syntax === 'ubl' ? '>2026-03-04<' : '>20260304<', ">{$text}<");
    }

    #[DataProvider('syntaxes')]
    public function test_unreadable_optional_date_is_left_out_and_reported(string $syntax): void {
        [$due, $delivery] = $syntax === 'ubl' ? ['>2026-04-03<', '>2026-03-01<'] : ['>20260403<', '>20260301<'];

        [$document, $notices] = $this->read($syntax, $due, '>demnächst<');
        $this->assertNull($document->getDueDate());
        $this->assertCount(1, $notices);
        $this->assertStringContainsString($syntax === 'ubl' ? 'cbc:DueDate' : 'ram:DueDateDateTime', $notices[0]);
        $this->assertStringNotContainsString('demnächst', $notices[0]);

        [$document, $notices] = $this->read($syntax, $delivery, '>20260231<');
        $this->assertNull($document->getDeliveryDate());
        $this->assertCount(1, $notices);

        [$document, $notices] = $this->read($syntax, $due, '><');
        $this->assertNull($document->getDueDate());
        $this->assertSame([], $notices);
    }

    /** @return array<string, array{string, string, string, int}> */
    public static function payableAmounts(): array {
        $cases = [];
        foreach (['ubl', 'cii'] as $syntax) {
            $cases["{$syntax} Dezimalzahl"] = [$syntax, '83.30', '83.30', 0];
            $cases["{$syntax} mit Vorzeichen"] = [$syntax, '+83.3', '83.30', 0];
            $cases["{$syntax} Text"] = [$syntax, 'abc', '0.00', 1];
            $cases["{$syntax} leer"] = [$syntax, '', '0.00', 1];
            $cases["{$syntax} Komma mit drei Stellen"] = [$syntax, '1,234', '0.00', 1];
            $cases["{$syntax} deutsche Schreibweise"] = [$syntax, '1.234,56', '1234.56', 1];
            $cases["{$syntax} fremde Währung"] = [$syntax, '83.30 USD', '0.00', 1];
        }

        return $cases;
    }

    #[DataProvider('payableAmounts')]
    public function test_payable_amount_is_not_guessed(string $syntax, string $text, string $expected, int $notices): void {
        $tag = $syntax === 'ubl' ? 'cbc:PayableAmount' : 'ram:DuePayableAmount';
        [$document, $found] = $this->read($syntax, "~(<{$tag}[^>]*>)[^<]*~", '${1}' . $text);

        $this->assertSame($expected, $document->getPayableAmount()->getAmount());
        $this->assertCount($notices, $found);
        if ($notices > 0) {
            $this->assertStringContainsString($tag, $found[0]);
        }
    }

    #[DataProvider('syntaxes')]
    public function test_missing_payable_amount_is_reported(string $syntax): void {
        $tag = $syntax === 'ubl' ? 'cbc:PayableAmount' : 'ram:DuePayableAmount';
        [$document, $notices] = $this->read($syntax, "~<{$tag}[^>]*>[^<]*</{$tag}>~", '');

        $this->assertTrue($document->getPayableAmount()->isZero());
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('fehlt', $notices[0]);
    }

    #[DataProvider('syntaxes')]
    public function test_line_amount_and_price_are_reported_with_their_line(string $syntax): void {
        foreach ($syntax === 'ubl' ? ['cbc:LineExtensionAmount', 'cbc:PriceAmount'] : ['ram:LineTotalAmount', 'ram:ChargeAmount'] as $tag) {
            $line = $syntax === 'ubl' ? 'cac:InvoiceLine' : 'ram:IncludedSupplyChainTradeLineItem';
            [, $notices] = $this->read($syntax, "~(<{$line}[^>]*>.*?<{$tag}[^>]*>)[^<]*~s", '${1}k.A.');

            $this->assertCount(1, $notices);
            $this->assertStringStartsWith('Position 1: ', $notices[0]);
        }
    }

    #[DataProvider('syntaxes')]
    public function test_charge_indicator_follows_xsd_boolean(string $syntax): void {
        foreach (['1' => [true, 0], 'true' => [true, 0], '0' => [false, 0], 'false' => [false, 0], 'x' => [false, 1]] as $text => [$charge, $count]) {
            [$document, $notices] = $this->read($syntax, $syntax === 'ubl' ? '~(<cbc:ChargeIndicator[^>]*>)[^<]*~' : '~(<udt:Indicator[^>]*>)[^<]*~', '${1}' . $text);

            $this->assertSame($charge, $document->getAllowanceCharges()[0]->isCharge(), (string) $text);
            $this->assertCount($count, $notices);
        }
    }

    #[DataProvider('syntaxes')]
    public function test_tax_rate_is_read_whole_or_reported(string $syntax): void {
        [$line, $rate] = $syntax === 'ubl' ? ['cac:InvoiceLine', 'cbc:Percent'] : ['ram:IncludedSupplyChainTradeLineItem', 'ram:RateApplicablePercent'];

        [$document, $notices] = $this->read($syntax, "~(<{$line}[^>]*>.*?<{$rate}[^>]*>)[^<]*~s", '${1}19,5');
        $this->assertSame(19.5, $document->getLines()[0]->getTaxPercent());
        $this->assertSame([], $notices);

        foreach (["~(<{$line}[^>]*>.*?<{$rate}[^>]*>)[^<]*~s" => '${1}neunzehn', "~(<{$line}[^>]*>.*?)<{$rate}[^>]*>[^<]*</{$rate}>~s" => '$1'] as $search => $replace) {
            [$document, $notices] = $this->read($syntax, $search, $replace);
            $this->assertSame(0.0, $document->getLines()[0]->getTaxPercent());
            $this->assertCount(1, $notices);
            $this->assertStringContainsString('Steuersatz', $notices[0]);
        }
    }

    /** Ohne Text ginge der Grund eines Rabatts mit einem unbekannten Code still verloren. */
    #[DataProvider('syntaxes')]
    public function test_reason_given_only_as_an_unknown_code_is_reported(string $syntax): void {
        [$tag, $codeTag] = $syntax === 'cii' ? ['ram:Reason', 'ram:ReasonCode'] : ['cbc:AllowanceChargeReason', 'cbc:AllowanceChargeReasonCode'];

        [$document, $notices] = $this->read($syntax, "~<{$tag}([^>]*)>Treuerabatt</{$tag}>~", "<{$codeTag}\$1>ABK</{$codeTag}>");
        $this->assertNull($document->getAllowanceCharges()[0]->getReason());
        $this->assertCount(1, $notices);

        [, $notices] = $this->read($syntax, "~<{$tag}([^>]*)>Treuerabatt</{$tag}>~", "<{$codeTag}\$1>95</{$codeTag}>");
        $this->assertSame([], $notices);
    }

    #[DataProvider('syntaxes')]
    public function test_unknown_payment_means_code_is_reported(string $syntax): void {
        [$document, $notices] = $this->read($syntax, '>58<', '>76<');

        $this->assertNull($document->getPaymentMeansCode());
        $this->assertSame('76', $document->getPaymentInstructions()[0]->getTypeCode());
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('Zahlungsart', $notices[0]);
    }

    /** @return array{Document, list<string>} */
    private function read(string $syntax, ?string $search = null, string $replace = '', InvoiceType $type = InvoiceType::INVOICE): array {
        $document = ERechnungDocumentBuilder::create('R-1')
            ->withInvoiceType($type)
            ->withIssueDate(new DateTimeImmutable('2026-03-04'))
            ->withDueDate(new DateTimeImmutable('2026-04-03'))
            ->withDeliveryDate(new DateTimeImmutable('2026-03-01'))
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withSellerBankAccount('DE89370400440532013000', 'COBADEFFXXX')
            ->withBuyer('Käufer AG')
            ->withPaymentMeans(PaymentMeansCode::SEPA_CREDIT_TRANSFER)
            ->addLine('Ware', 8.0, 10.0)
            ->addDiscount(10.00, 'Treuerabatt')
            ->build();

        $xml = $syntax === 'cii' ? $document->toCiiXml() : $document->toUblXml();
        if ($search !== null) {
            $xml = (string) preg_replace($search[0] === '~' ? $search : '~' . preg_quote($search, '~') . '~', $replace, $xml, 1, $count);
            $this->assertSame(1, $count, "{$search} fehlt im Beleg");
        }
        $parser = new ERechnungParser;

        return [$parser->parse($xml), $parser->getNotices()];
    }

    /** Die ausgewiesene Steuersumme gilt; eine abweichende Aufschlüsselung wird gemeldet (BR-CO-14). */
    #[DataProvider('syntaxes')]
    public function test_the_stated_tax_total_is_read(string $syntax): void {
        [$document, $notices] = $this->read(
            $syntax,
            $syntax === 'cii' ? '~(<ram:TaxTotalAmount[^>]*>)13\.30<~' : '~(<cac:TaxTotal>\s*<cbc:TaxAmount[^>]*>)13\.30<~',
            '${1}133.00<'
        );

        $this->assertSame('133.00', $document->getTaxAmount()->getAmount());
        $this->assertSame('13.30', $document->getTaxTotal()?->getSubtotals()[0]->getTaxAmount()->getAmount());
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('weicht von der Steueraufschlüsselung ab', $notices[0]);
    }

    /** Das Profil MINIMUM kennt keine Aufschlüsselung, nur die Steuersumme. */
    #[DataProvider('syntaxes')]
    public function test_a_tax_total_without_breakdown_is_read(string $syntax): void {
        [$document, $notices] = $this->read(
            $syntax,
            $syntax === 'cii' ? '~</ram:SpecifiedTradeSettlementPaymentMeans>\K\s*<ram:ApplicableTradeTax>.*?</ram:ApplicableTradeTax>~s' : '~<cac:TaxSubtotal.*?</cac:TaxSubtotal>~s'
        );

        $this->assertSame('13.30', $document->getTaxAmount()->getAmount());
        $this->assertSame([], $document->getTaxTotal()?->getSubtotals());
        $this->assertSame([], $notices);
    }

    /** Die Steuer in Buchwährung (BT-111) darf vor der Rechnungssteuer stehen. */
    #[DataProvider('syntaxes')]
    public function test_the_tax_total_follows_the_currency_of_the_invoice(string $syntax): void {
        [$document, $notices] = $syntax === 'cii'
            ? $this->read($syntax, '<ram:TaxTotalAmount ', '<ram:TaxTotalAmount currencyID="CHF">12.50</ram:TaxTotalAmount><ram:TaxTotalAmount ')
            : $this->read($syntax, '<cac:TaxTotal>', '<cac:TaxTotal><cbc:TaxAmount currencyID="CHF">12.50</cbc:TaxAmount></cac:TaxTotal><cac:TaxTotal>');

        $this->assertSame('13.30', $document->getTaxAmount()->getAmount());
        $this->assertCount(1, $document->getTaxTotal()?->getSubtotals() ?? []);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('BT-111', $notices[0]);
    }

    /** ZUGFeRD 1.0 führt Unterlagen und Zeiträume; gelesen werden sie nicht, verschwiegen auch nicht. */
    public function test_unread_references_of_zugferd1_are_reported(): void {
        $xml = File::read(dirname(__DIR__) . '/resources/zugferd_1p0_comfort_einfach.xml');
        $parser = new ERechnungParser;
        $parser->parse($xml);
        $this->assertSame([], $parser->getNotices());

        $parser = new ERechnungParser;
        $parser->parse(str_replace(
            ['</ram:ApplicableSupplyChainTradeAgreement>', '<ram:SpecifiedTradePaymentTerms>'],
            [
                '<ram:AdditionalReferencedDocument><ram:ID>A-1</ram:ID></ram:AdditionalReferencedDocument></ram:ApplicableSupplyChainTradeAgreement>',
                '<ram:BillingSpecifiedPeriod/><ram:SpecifiedTradePaymentTerms>',
            ],
            $xml
        ));
        $this->assertCount(2, $parser->getNotices());
        $this->assertStringContainsString('ram:AdditionalReferencedDocument', $parser->getNotices()[0]);
        $this->assertStringContainsString('ram:BillingSpecifiedPeriod', $parser->getNotices()[1]);
    }
}

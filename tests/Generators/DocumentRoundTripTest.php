<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DocumentRoundTripTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use BackedEnum;
use CommonToolkit\Enums\{CountryCode, CurrencyCode};
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Entities\{AllowanceCharge, DirectDebit, Document, InvoiceLine, MonetaryTotal, Party, PaymentInstruction, PaymentTerms, Period, PostalAddress, SupportingDocument, TaxSubtotal, TaxTotal};
use ERechnungToolkit\Enums\{AllowanceChargeReasonCode, ERechnungProfile, InvoiceType, PaymentMeansCode, TaxCategory, UnitCode};
use ERechnungToolkit\Parsers\ERechnungParser;
use ERechnungToolkit\Validators\{CiiSchemaValidator, KositValidator, UblSchemaValidator};
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Tests\Contracts\BaseTestCase;

/**
 * Rundreise eines vollständig gefüllten Belegs: Was das Modell trägt, steht nach
 * Schreiben und Lesen in jeder Syntax wieder da.
 */
class DocumentRoundTripTest extends BaseTestCase {
    /** Angaben ohne Element in EN 16931: Name der Bank und Fristen, die nur im Text der Zahlungsbedingungen stehen. */
    private const NOT_IN_THE_MODEL = ['bankName'];

    /** @return array<string, array{string, InvoiceType}> */
    public static function documents(): array {
        return [
            'Rechnung UBL' => ['ubl', InvoiceType::INVOICE],
            'Rechnung CII' => ['cii', InvoiceType::INVOICE],
            'Gutschrift UBL' => ['ubl', InvoiceType::CREDIT_NOTE],
            'Gutschrift CII' => ['cii', InvoiceType::CREDIT_NOTE],
            'Selbst ausgestellte Rechnung UBL' => ['ubl', InvoiceType::SELF_BILLED_INVOICE],
        ];
    }

    #[DataProvider('documents')]
    public function test_every_field_survives(string $syntax, InvoiceType $type): void {
        $document = $this->document($type);
        $xml = $syntax === 'cii' ? $document->toCiiXml() : $document->toUblXml();
        $this->assertSame([], $syntax === 'cii' ? (new CiiSchemaValidator)->validate($xml) : (new UblSchemaValidator)->validate($xml));

        $parser = new ERechnungParser;
        $read = $parser->parse($xml);

        $this->assertSame([], $parser->getNotices());
        $this->assertSame($this->values($document), $this->values($read));
    }

    #[DataProvider('documents')]
    public function test_payee_and_rounding_are_kosit_valid(string $syntax, InvoiceType $type): void {
        $validator = new KositValidator;
        if (!$validator->isAvailable()) {
            $this->markTestSkipped('KoSIT-Validator nicht verfügbar (Java-Laufzeit fehlt).');
        }
        $document = $this->document($type);
        $result = $validator->validate($syntax === 'cii' ? $document->toCiiXml() : $document->toUblXml());

        $this->assertSame([], array_map(static fn ($m) => $m->getCode() . ' ' . $m->getText(), [...$result->getErrors(), ...$result->getWarnings()]));
    }

    /** Lastschrift: Mandat, Gläubiger-ID und belastetes Konto statt eines Überweisungskontos. */
    #[DataProvider('documents')]
    public function test_direct_debit_survives_and_is_valid(string $syntax, InvoiceType $type): void {
        $document = $this->document($type, directDebit: true);
        $xml = $syntax === 'cii' ? $document->toCiiXml() : $document->toUblXml();
        $this->assertSame([], $syntax === 'cii' ? (new CiiSchemaValidator)->validate($xml) : (new UblSchemaValidator)->validate($xml));
        $this->assertSame($this->values($document), $this->values((new ERechnungParser)->parse($xml)));

        $validator = new KositValidator;
        if ($validator->isAvailable()) {
            $result = $validator->validate($xml);
            $this->assertSame([], array_map(static fn ($m) => $m->getCode() . ' ' . $m->getText(), [...$result->getErrors(), ...$result->getWarnings()]));
        }
    }

    public function test_narrow_profiles_leave_out_what_their_schema_lacks(): void {
        foreach ([ERechnungProfile::MINIMUM, ERechnungProfile::BASIC_WL, ERechnungProfile::BASIC] as $profile) {
            $cii = $this->document(InvoiceType::INVOICE, profile: $profile)->toCiiXml();

            foreach (['ram:TaxPointDate', 'ram:SpecifiedProcuringProject', 'ram:RoundingAmount', 'ram:ReceivableSpecifiedTradeAccountingAccount'] as $element) {
                $this->assertStringNotContainsString("<{$element}", $cii, $profile->name);
            }
            $this->assertSame($profile !== ERechnungProfile::MINIMUM, str_contains($cii, '<ram:PayeeTradeParty'), $profile->name);
        }
    }

    private function document(InvoiceType $type, bool $directDebit = false, ERechnungProfile $profile = ERechnungProfile::XRECHNUNG): Document {
        $euro = CurrencyCode::Euro;
        $money = static fn (string $amount): Money => Money::of($amount, $euro);
        $seller = new Party(
            name: 'Verkäufer GmbH',
            postalAddress: new PostalAddress(streetName: 'Verkäuferstraße 1', additionalStreetName: 'Hinterhaus', postalCode: '10115', city: 'Berlin', countrySubdivision: 'Berlin', country: CountryCode::Germany),
            vatId: 'DE123456789',
            taxRegistrationId: '201/123/45678',
            legalEntityId: 'L-1',
            endpointId: 'rechnung@verkaeufer.de',
            endpointScheme: 'EM',
            contactName: 'Max Müller',
            contactPhone: '+49 30 123456',
            contactEmail: 'kontakt@verkaeufer.de',
            legalRegistrationId: 'HRB 1234',
        );
        $payee = new Party(name: 'Factoring Bank AG', legalEntityId: '4000001123452', legalEntityScheme: '0088', legalRegistrationId: 'HRB 9876');
        if (!$directDebit) {
            $payee = $payee->withBankingInfo('DE02120300000000202051', 'BYLADEM1001', accountName: 'Factoring Bank AG');
        }

        $document = new Document(
            id: 'XR-2026-0900',
            issueDate: new DateTimeImmutable('2026-09-17'),
            invoiceType: $type,
            seller: $seller,
            buyer: new Party(
                name: 'Käufer AG',
                postalAddress: new PostalAddress(streetName: 'Amtsweg 1', postalCode: '80333', city: 'München', country: CountryCode::Germany),
                vatId: 'DE987654321',
                legalEntityId: 'K-7',
                endpointId: 'eingang@kaeufer.de',
                endpointScheme: 'EM',
                legalRegistrationId: 'HRB 5678',
            ),
            currency: $euro,
            profile: $profile,
            dueDate: new DateTimeImmutable('2026-10-17'),
            taxPointDate: new DateTimeImmutable('2026-09-10'),
            buyerReference: 'BR-1',
            orderReference: 'PO-4711',
            contractReference: 'V-2026-01',
            projectReference: 'PRJ-2026-03',
            paymentMeansCode: $directDebit ? PaymentMeansCode::SEPA_DIRECT_DEBIT : PaymentMeansCode::SEPA_CREDIT_TRANSFER,
            paymentTerms: new PaymentTerms(note: 'Zahlbar bis 17.10.2026 ohne Abzug.'),
            payee: $payee,
            deliveryParty: new Party(
                name: 'Lager Nord',
                postalAddress: new PostalAddress(streetName: 'Hafenstraße 5', postalCode: '20457', city: 'Hamburg', country: CountryCode::Germany),
                legalEntityId: '4000001543212',
                legalEntityScheme: '0088',
            ),
            deliveryDate: new DateTimeImmutable('2026-09-10'),
            precedingInvoiceReference: 'XR-2026-0899',
        );
        if ($directDebit) {
            $document->addPaymentInstruction(new PaymentInstruction('59'))
                ->setDirectDebit(new DirectDebit('MANDAT-1', 'DE98ZZZ09999999999', 'DE89370400440532013000'));
        } else {
            $document->addPaymentInstruction(new PaymentInstruction('58', 'DE02120300000000202051', 'BYLADEM1001', 'Factoring Bank AG'))
                ->addPaymentInstruction(new PaymentInstruction('58', 'DE89370400440532013000'));
        }

        $line = new InvoiceLine(
            id: '1',
            quantity: 3.0,
            unitCode: UnitCode::HOUR,
            netAmount: $money('90.00'),
            itemName: 'Beratung',
            unitPrice: $money('100.00'),
            taxCategory: TaxCategory::STANDARD,
            taxPercent: 19.0,
            itemDescription: 'Beratung vor Ort',
            sellersItemId: 'B-100',
            buyersItemId: 'K-9',
            standardItemId: '4006381333931',
            standardItemScheme: '0160',
            note: 'Termin im September',
            baseQuantity: 3.0,
            accountingCost: 'KST-4711',
            period: Period::between(new DateTimeImmutable('2026-09-02'), new DateTimeImmutable('2026-09-09')),
            objectIdentifier: 'TICKET-1',
            objectIdentifierScheme: 'AAJ',
        );
        $line->addAllowanceCharge(new AllowanceCharge(false, $money('10.00'), AllowanceChargeReasonCode::DISCOUNT, 'Rabatt', $money('100.00'), 10.0));
        $document->addLine($line)
            ->addAllowanceCharge(new AllowanceCharge(true, $money('12.75'), AllowanceChargeReasonCode::FREIGHT, 'Versand', null, null, TaxCategory::STANDARD, 19.0))
            ->addAllowanceCharge(new AllowanceCharge(false, $money('2.75'), AllowanceChargeReasonCode::DISCOUNT, 'Treuerabatt', null, null, TaxCategory::STANDARD, 19.0))
            ->addNote('Vielen Dank für Ihren Auftrag.')
            ->setRemittanceInformation('XR-2026-0900')
            ->setInvoicingPeriod(Period::between(new DateTimeImmutable('2026-09-01'), new DateTimeImmutable('2026-09-30')))
            ->setInvoicedObject('SLA-1', 'AAJ')
            ->addSupportingDocument(new SupportingDocument('LN-1', 'Leistungsnachweis', null, "Tag;Stunden\n1;3\n", 'text/csv', 'nachweis.csv'))
            ->setTaxTotal(new TaxTotal($money('19.00'), [new TaxSubtotal($money('100.00'), $money('19.00'), TaxCategory::STANDARD, 19.0)]))
            ->setMonetaryTotal(new MonetaryTotal(
                lineExtensionAmount: $money('90.00'),
                taxExclusiveAmount: $money('100.00'),
                taxInclusiveAmount: $money('119.00'),
                payableAmount: $money('68.96'),
                allowanceTotalAmount: $money('2.75'),
                chargeTotalAmount: $money('12.75'),
                prepaidAmount: $money('50.00'),
                payableRoundingAmount: $money('-0.04'),
            ));

        return $document;
    }

    /** Alle Angaben eines Modellobjekts, gelesen über seine Getter ohne Parameter. */
    private function values(mixed $value): mixed {
        return match (true) {
            is_array($value) => array_map($this->values(...), $value),
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeImmutable => $value->format('Y-m-d'),
            $value instanceof Money => $value->getAmount() . ' ' . $value->getCurrency()->value,
            is_object($value) => $this->objectValues($value),
            default => $value,
        };
    }

    /** @return array<string, mixed> */
    private function objectValues(object $object): array {
        $values = [];
        foreach ((new ReflectionClass($object))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $field = lcfirst(substr($method->getName(), 3));
            if (str_starts_with($method->getName(), 'get') && $method->getNumberOfParameters() === 0 && !$method->isStatic() && !in_array($field, self::NOT_IN_THE_MODEL, true)) {
                $values[$field] = $this->values($method->invoke($object));
            }
        }

        return $values;
    }
}

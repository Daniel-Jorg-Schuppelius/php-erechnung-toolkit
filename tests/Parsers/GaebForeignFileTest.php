<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebForeignFileTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Enums\CurrencyCode;
use ERechnungToolkit\Enums\{GaebFormat, GaebPhase};
use ERechnungToolkit\Helper\Gaeb\GaebFormatDetector;
use ERechnungToolkit\Parsers\{Gaeb2000Parser, GaebCostingParser, GaebDaXmlParser, GaebReader};
use ERechnungToolkit\Validators\GaebSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * GAEB-Dateien fremder Programme: Eine Währung, die nicht bekannt ist, fällt auf,
 * und ein Präfix am GAEB-Namensraum ändert nichts am Inhalt.
 */
class GaebForeignFileTest extends BaseTestCase {
    /** @return array<string, array{string, bool}> */
    public static function currencies(): array {
        return [
            'bekannt' => ['<Cur>CHF</Cur>', false],
            'klein geschrieben' => ['<Cur>chf</Cur>', false],
            'unbekannt' => ['<Cur>ZZZ</Cur>', true],
            'leer' => ['<Cur></Cur>', true],
            'fehlt' => ['', true],
        ];
    }

    #[DataProvider('currencies')]
    public function test_currency_of_a_bill_of_quantity(string $element, bool $reported): void {
        $boq = (new GaebDaXmlParser)->parse($this->bill($element));

        $this->assertSame($reported ? CurrencyCode::Euro : CurrencyCode::SwissFranc, $boq->getCurrency());
        $this->assertWarning($reported, $boq->getWarnings());
    }

    #[DataProvider('currencies')]
    public function test_currency_of_a_trade_document(string $element, bool $reported): void {
        $xml = str_replace('<Cur>EUR</Cur>', $element, $this->fixture('preisangebot.X94'), $replaced);
        $this->assertSame(2, $replaced);
        $order = (new GaebDaXmlParser)->parseOrder($xml);

        $this->assertSame($reported ? CurrencyCode::Euro : CurrencyCode::SwissFranc, $order->getItems()[0]->getPrice()?->getCurrency());
        $this->assertWarning($reported, $order->getWarnings());
    }

    #[DataProvider('currencies')]
    public function test_currency_of_a_costing(string $element, bool $reported): void {
        $costing = (new GaebCostingParser)->parse($this->costing($element));

        $this->assertSame($reported ? CurrencyCode::Euro : CurrencyCode::SwissFranc, $costing->getElements()[0]->getUnitPrice()?->getCurrency());
        $this->assertWarning($reported, $costing->getWarnings());
    }

    #[DataProvider('currencies')]
    public function test_currency_of_a_keyword_file(string $element, bool $reported): void {
        $field = str_replace(['<Cur>', '</Cur>'], ['[Wae]', '[end]'], $element);
        $boq = (new Gaeb2000Parser)->parse("#begin[GAEB]\n#begin[PrjInfo]\n{$field}\n#end[PrjInfo]\n#begin[LV]\n#begin[Position]\n[OZ]1[end]\n[Menge]2[end]\n[EP]3,50[end]\n#end[Position]\n#end[LV]\n#end[GAEB]\n");

        $this->assertSame($reported ? CurrencyCode::Euro : CurrencyCode::SwissFranc, $boq->getCurrency());
        $this->assertWarning($reported, $boq->getWarnings());
    }

    /** Ohne Beträge ist die fehlende Währung kein Hinweis wert: Mengenermittlung und Ausschreibung ohne Preise. */
    public function test_missing_currency_without_amounts_is_silent(): void {
        $this->assertSame([], (new GaebDaXmlParser)->parse(str_replace('<UP>3.50</UP><IT>7.00</IT>', '', $this->bill('')))->getWarnings());
    }

    /** @return array<string, array{string}> */
    public static function prefixes(): array {
        return ['kurz' => ['g'], 'mit Bindestrich' => ['gaeb-da']];
    }

    #[DataProvider('prefixes')]
    public function test_prefixed_bill_of_quantity_reads_like_an_unprefixed_one(string $prefix): void {
        $xml = $this->fixture('vorbemerkungen.X83');
        $prefixed = $this->prefixed($xml, $prefix);

        $this->assertSame(['format' => GaebFormat::DaXml, 'phase' => GaebPhase::RequestForBid, 'phaseCode' => '83'], (new GaebFormatDetector)->detect($prefixed));
        $this->assertEquals((new GaebReader)->read($xml), (new GaebReader)->read($prefixed));
        $this->assertSame((new GaebSchemaValidator)->validate($xml), (new GaebSchemaValidator)->validate($prefixed));
        $this->assertGreaterThan(0, (new GaebReader)->read($prefixed)->countItems());
    }

    #[DataProvider('prefixes')]
    public function test_prefixed_trade_document_reads_like_an_unprefixed_one(string $prefix): void {
        $xml = $this->fixture('preisangebot.X94');

        $this->assertEquals((new GaebReader)->readOrder($xml), (new GaebReader)->readOrder($this->prefixed($xml, $prefix)));
    }

    /** Ob die Kostengruppen ausgeschrieben sind, zeigt sich nur am Elementnamen. */
    #[DataProvider('prefixes')]
    public function test_prefixed_costing_reads_like_an_unprefixed_one(string $prefix): void {
        $xml = str_replace(['<EleNo>', '</EleNo>'], ['<ElePart>', '</ElePart>'], $this->costing('<Cur>EUR</Cur>'));
        $costing = (new GaebCostingParser)->parse($this->prefixed($xml, $prefix));

        $this->assertEquals((new GaebCostingParser)->parse($xml), $costing);
        $this->assertFalse($costing->hasFullElementNumbers());
        $this->assertStringContainsString('X51.1', (new GaebSchemaValidator)->validate($this->prefixed($xml, $prefix))[0]);
    }

    /** Ältere Dateien nennen ihre Phase nur im Element. */
    public function test_phase_of_a_prefixed_file_without_phase_in_the_namespace(): void {
        $xml = str_replace('GAEB_DA_XML/DA83/3.3', 'GAEB_DA_XML/200407', $this->bill('<Cur>EUR</Cur>'));
        $prefixed = $this->prefixed($xml, 'g');

        $this->assertSame('83', (new GaebDaXmlParser)->parse($prefixed)->getPhaseCode());
        $this->assertSame(GaebPhase::RequestForBid, (new GaebFormatDetector)->detect($prefixed)['phase']);
        $this->assertSame(['phase' => '83', 'version' => '3.1'], (new GaebSchemaValidator)->detect($prefixed));
    }

    /** @param list<string> $warnings */
    private function assertWarning(bool $expected, array $warnings): void {
        $this->assertCount($expected ? 1 : 0, $warnings, implode("\n", $warnings));
        if ($expected) {
            $this->assertStringContainsString('Währung', $warnings[0]);
            $this->assertStringContainsString('EUR', $warnings[0]);
        }
    }

    private function prefixed(string $xml, string $prefix): string {
        $xml = (string) preg_replace('#<(/?)(?=[A-Za-z])#', "<\$1{$prefix}:", $xml);

        return str_replace('xmlns="', "xmlns:{$prefix}=\"", $xml);
    }

    private function bill(string $currency): string {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA83/3.3">
              <GAEBInfo><Version>3.3</Version><VersDate>2021-05</VersDate><Date>2026-01-01</Date></GAEBInfo>
              <Award><DP>83</DP><AwardInfo>{$currency}</AwardInfo><BoQ ID="B1"><BoQInfo><Name>1</Name></BoQInfo><BoQBody><Itemlist>
                <Item ID="I1" RNoPart="0010"><Qty>2.000</Qty><QU>m2</QU><UP>3.50</UP><IT>7.00</IT></Item>
              </Itemlist></BoQBody></BoQ></Award>
            </GAEB>
            XML;
    }

    private function costing(string $currency): string {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA51/3.3">
              <ElementalCosting><DP>51</DP><ECInfo><Name>KB</Name>{$currency}</ECInfo><ECBody>
                <CostElement><EleNo>300</EleNo><Descr>Baukonstruktion</Descr><Qty>1.000</Qty><QU>m2</QU><UP>1450.00</UP></CostElement>
              </ECBody></ElementalCosting>
            </GAEB>
            XML;
    }

    private function fixture(string $name): string {
        $content = file_get_contents(__DIR__ . '/../resources/gaeb/' . $name);
        $this->assertIsString($content);

        return $content;
    }
}

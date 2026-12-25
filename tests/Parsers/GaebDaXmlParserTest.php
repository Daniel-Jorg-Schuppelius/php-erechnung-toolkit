<?php
/*
 * Created on   : Sat Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebDaXmlParserTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebCostType, GaebItem, GaebParty, GaebTextComplement};
use ERechnungToolkit\Enums\{GaebAlternativeBidStatus, GaebChangeOrderInitiator, GaebChangeOrderPhase, GaebChangeOrderStatus, GaebItemType, GaebMarkupType, GaebPhase};
use ERechnungToolkit\Generators\GaebDaXmlGenerator;
use ERechnungToolkit\Parsers\GaebDaXmlParser;
use ERechnungToolkit\Validators\GaebSchemaValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the GAEB DA XML reader and writer. All fixtures are self-authored
 * after the published rules — no licensed sample data.
 */
class GaebDaXmlParserTest extends BaseTestCase {
    private GaebDaXmlParser $parser;

    protected function setUp(): void {
        parent::setUp();
        $this->parser = new GaebDaXmlParser;
    }

    private function fixture(string $name): string {
        $content = file_get_contents(__DIR__ . '/../resources/gaeb/' . $name);
        $this->assertIsString($content);

        return $content;
    }

    private function sample(): string {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA83/3.3">
  <GAEBInfo><Version>3.3</Version><VersDate>2021-05</VersDate><ProgSystem>Fixture</ProgSystem></GAEBInfo>
  <PrjInfo><NamePrj>Prüffall</NamePrj><Cur>EUR</Cur></PrjInfo>
  <Award>
    <DP>83</DP>
    <AwardInfo>
      <Cur>EUR</Cur>
      <COInfo>
        <CONo>N1</CONo>
        <COPhase>CallChangOrder</COPhase>
        <COStatus>Filed</COStatus>
        <COInit>Owner</COInit>
        <COReas>Baugrund weicht ab</COReas>
        <CODate>2026-03-12</CODate>
      </COInfo>
      <COInfo>
        <CONo>N2</CONo>
        <COPhase>SupplBid</COPhase>
        <COStatus>Offered</COStatus>
        <COInit>Contractor</COInit>
      </COInfo>
    </AwardInfo>
    <BoQ ID="BOQ-1">
      <BoQInfo>
        <Name>1</Name>
        <Totals>
          <Total>10000.00</Total>
          <DiscountPcnt>3.000000</DiscountPcnt>
          <TotAfterDisc>9700.00</TotAfterDisc>
        </Totals>
        <NoUPComps>2</NoUPComps>
        <LblUPComp1 Type="Wages">Lohn</LblUPComp1>
        <LblUPComp2 Type="Material">Stoffe</LblUPComp2>
      </BoQInfo>
      <BoQBody>
        <BoQCtgy ID="G-001" RNoPart="001">
          <LblTx><p><span>Erdarbeiten</span></p></LblTx>
          <BoQBody>
            <Itemlist>
              <Item RNoPart="0010">
                <UPBkdn>Yes</UPBkdn>
                <Qty>450.000</Qty>
                <QU>m3</QU>
                <UP>20.000</UP>
                <UPComp1>15.000</UPComp1>
                <UPComp2>5.000</UPComp2>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Boden lösen</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Item>
              <Item RNoPart="0010" RNoIndex="A">
                <Provis>WithTotal</Provis>
                <Qty>1.000</Qty>
                <QU>Psch</QU>
                <Description><CompleteText>
                  <ComplTSB>Yes</ComplTSB>
                  <DetailTxt>
                    <Text><p><span>Wasserhaltung mit einer</span></p></Text>
                    <TextComplement MarkLbl="60" Kind="Bidder">
                      <ComplCaption><span>Leistung von</span></ComplCaption>
                      <ComplBody><span>.....</span></ComplBody>
                      <ComplTail><span>kW.</span></ComplTail>
                    </TextComplement>
                  </DetailTxt>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Wasserhaltung</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Item>
              <Item RNoPart="0020">
                <ALNGroupNo>1</ALNGroupNo>
                <ALNSerNo>0</ALNSerNo>
                <Qty>10.000</Qty>
                <QU>m2</QU>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Grundausführung</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Item>
              <Item RNoPart="0030">
                <Qty>1.000</Qty>
                <QU>Stck</QU>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Leitbeschreibung</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
                <SumDescr>Yes</SumDescr>
                <SubDescr><SubDNo>01</SubDNo><Qty>2.000</Qty><QU>Stck</QU></SubDescr>
              </Item>
              <MarkupItem RNoPart="0040">
                <MarkupType>AllInCat</MarkupType>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Zuschlag</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </MarkupItem>
              <Item RNoPart="0050">
                <CONo>N1</CONo>
                <COStatus>Offered</COStatus>
                <Qty>5.000</Qty>
                <QU>m</QU>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Nachtragsposition</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Item>
              <Item RNoPart="0060">
                <NotOffered>Yes</NotOffered>
                <HourIt>Yes</HourIt>
                <Qty>3.000</Qty>
                <QU>h</QU>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Stundenlohnarbeit, nicht angeboten</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Item>
              <Item RNoPart="0070">
                <QtyTBD>Yes</QtyTBD>
                <QU>m</QU>
                <VAT>19.00</VAT>
                <DiscountPcnt>2.500000</DiscountPcnt>
                <BidComm><p><span>Ausführung nur bei frostfreier Witterung</span></p></BidComm>
                <AlterBidStatus>Modified</AlterBidStatus>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Freie Menge mit Bieterkommentar</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Item>
              <Remark>
                <Description><CompleteText>
                  <OutlineText><OutlTxt><TextOutlTxt><p><span>Hinweis ohne Ordnungszahl</span></p></TextOutlTxt></OutlTxt></OutlineText>
                </CompleteText></Description>
              </Remark>
            </Itemlist>
          </BoQBody>
        </BoQCtgy>
      </BoQBody>
    </BoQ>
  </Award>
</GAEB>
XML;
    }

    public function test_reads_version_phase_and_project(): void {
        $boq = $this->parser->parse($this->sample());

        $this->assertSame('3.3', $boq->getVersion());
        $this->assertSame(GaebPhase::RequestForBid, $boq->getPhase());
        $this->assertSame('83', $boq->getPhaseCode());
        $this->assertSame('Prüffall', $boq->getProjectName());
        $this->assertSame(1, $boq->countSections());
        $this->assertSame(9, $boq->countItems());
    }

    /** The index level lives in RNoIndex; without it ordinal numbers collide. */
    public function test_builds_ordinal_numbers_including_the_index_level(): void {
        $refs = [];
        foreach ($this->parser->parse($this->sample())->getItems() as $item) {
            $refs[] = $item->getReference();
        }

        $this->assertSame([
            '001.0010',
            '001.0010.A',
            '001.0020',
            '001.0030',
            '001.0040',
            '001.0050',
            '001.0060',
            '001.0070',
            '001.H01',
        ], $refs);
        $this->assertSame($refs, array_unique($refs));
    }

    public function test_reads_item_kinds_and_their_traits(): void {
        $byRef = [];
        foreach ($this->parser->parse($this->sample())->getItems() as $item) {
            $byRef[$item->getReference()] = $item;
        }

        $this->assertSame(GaebItemType::Standard, $byRef['001.0010']->getType());
        $this->assertSame(
            ['15.0000', '5.0000'],
            array_map(static fn (Money $share): string => $share->getAmount(), $byRef['001.0010']->getUnitPriceComponents())
        );
        $this->assertTrue($byRef['001.0010']->unitPriceComponentsAddUp());

        $this->assertSame(GaebItemType::Optional, $byRef['001.0010.A']->getType());
        $this->assertSame('WithTotal', $byRef['001.0010.A']->getProvisionKind());

        $this->assertSame(GaebItemType::Base, $byRef['001.0020']->getType());
        $this->assertSame('1', $byRef['001.0020']->getAlternativeGroup());
        $this->assertSame(0, $byRef['001.0020']->getAlternativeNo());

        $this->assertCount(1, $byRef['001.0030']->getSubDescriptions());
        $this->assertSame('2.000', $byRef['001.0030']->getSubDescriptions()[0]->getQuantity());

        $this->assertSame(GaebItemType::Markup, $byRef['001.0040']->getType());
        $this->assertSame(GaebMarkupType::AllInCategory, $byRef['001.0040']->getMarkupType());

        $this->assertSame(GaebItemType::Note, $byRef['001.H01']->getType());
    }

    /**
     * Addenda are marked by their number (CONo), never by STLNo - that element
     * does not even exist in the 3.3 schema.
     */
    public function test_reads_addendum_number_and_status(): void {
        $byRef = [];
        foreach ($this->parser->parse($this->sample())->getItems() as $item) {
            $byRef[$item->getReference()] = $item;
        }

        $addendum = $byRef['001.0050'];
        $this->assertTrue($addendum->isAddendum());
        $this->assertSame('N1', $addendum->getChangeOrderNo());
        $this->assertSame(GaebChangeOrderStatus::Offered, $addendum->getChangeOrderStatus());
        $this->assertFalse($addendum->getChangeOrderStatus()->isFinal());

        $this->assertFalse($byRef['001.0010']->isAddendum());
        $this->assertNull($byRef['001.0010']->getChangeOrderNo());
    }

    public function test_keeps_text_complements_with_their_marks(): void {
        $byRef = [];
        foreach ($this->parser->parse($this->sample())->getItems() as $item) {
            $byRef[$item->getReference()] = $item;
        }

        $item = $byRef['001.0010.A'];
        $this->assertSame('Wasserhaltung mit einer [[TC:60]]', $item->getLongText());
        $this->assertCount(1, $item->getTextComplements());
        $this->assertSame('60', $item->getTextComplements()[0]->getMark());
        $this->assertTrue($item->getTextComplements()[0]->isBidderComplement());
        $this->assertSame('Leistung von', $item->getTextComplements()[0]->getCaption());
    }

    public function test_detects_mismatching_unit_price_components(): void {
        $xml = str_replace('<UPComp2>5.000</UPComp2>', '<UPComp2>1.000</UPComp2>', $this->sample());
        $byRef = [];
        foreach ($this->parser->parse($xml)->getItems() as $item) {
            $byRef[$item->getReference()] = $item;
        }

        $this->assertFalse($byRef['001.0010']->unitPriceComponentsAddUp());
    }

    /**
     * Writing and reading again must not lose anything. Written as an award
     * (X86) on purpose: the bid carries prices only, so it drops the texts by
     * design - see {@see GaebPhase::carriesTexts()}.
     */
    public function test_round_trip_keeps_structure_and_traits(): void {
        $original = $this->parser->parse($this->sample());
        $xml = (new GaebDaXmlGenerator)->generate($original, GaebPhase::Award, 'EUR', '2026-01-01', 'WorkDiary');

        // Die Kennung der Gruppe muss unverändert zurückkommen (xs:ID).
        $this->assertStringContainsString('<BoQCtgy ID="G-001"', $xml);
        $this->assertStringContainsString('<MarkupItem', $xml);
        $this->assertStringContainsString('<Remark', $xml);
        $this->assertStringContainsString('RNoIndex="A"', $xml);
        $this->assertStringContainsString('<Provis>WithTotal</Provis>', $xml);
        $this->assertStringContainsString('<ALNSerNo>0</ALNSerNo>', $xml);
        $this->assertStringContainsString('<SumDescr>Yes</SumDescr>', $xml);
        $this->assertStringContainsString('<ComplTSB>Yes</ComplTSB>', $xml);
        $this->assertStringContainsString('<TextComplement MarkLbl="60" Kind="Bidder">', $xml);
        $this->assertStringContainsString('<UPBkdn>Yes</UPBkdn>', $xml);
        $this->assertStringContainsString('<CONo>N1</CONo>', $xml);
        $this->assertStringContainsString('<COStatus>Offered</COStatus>', $xml);
        // „Nicht angeboten" gibt es nur in der Angebotsabgabe; die Auftrags-
        // erteilung kennt das Element nicht (Schema DA86).
        $this->assertStringNotContainsString('<NotOffered>Yes</NotOffered>', $xml);
        $this->assertStringContainsString('<QtyTBD>Yes</QtyTBD>', $xml);
        $this->assertStringContainsString('<DiscountPcnt>2.5</DiscountPcnt>', $xml);
        $this->assertStringContainsString('<TotAfterDisc>9700</TotAfterDisc>', $xml);
        $this->assertStringNotContainsString('[[TC:', $xml);
        // GAEBInfo describes the writing program, never the imported one.
        $this->assertStringContainsString('<ProgSystem>WorkDiary</ProgSystem>', $xml);

        $again = $this->parser->parse($xml);
        $this->assertSame($original->countItems(), $again->countItems());
        $this->assertSame($original->countSections(), $again->countSections());

        $refs = [];
        $types = [];
        foreach ($again->getItems() as $item) {
            $refs[] = $item->getReference();
            $types[] = $item->getType()->value;
        }
        $this->assertSame(['001.0010', '001.0010.A', '001.0020', '001.0030', '001.0040', '001.0050', '001.0060', '001.0070', '001.H01'], $refs);
        $this->assertSame(['standard', 'optional', 'base', 'standard', 'markup', 'standard', 'standard', 'note', 'note'], $types);
        $this->assertCount(2, $again->getUpComponents());
    }

    /** Same input and date produce byte identical output. */
    public function test_generator_is_deterministic(): void {
        $boq = $this->parser->parse($this->sample());
        $generator = new GaebDaXmlGenerator;

        $this->assertSame(
            $generator->generate($boq, GaebPhase::Bid, 'EUR', '2026-01-01'),
            $generator->generate($boq, GaebPhase::Bid, 'EUR', '2026-01-01')
        );
    }

    /**
     * Angebotsmerkmale: „nicht angeboten" ist etwas anderes als der Preis 0,00,
     * freie Menge, Stundenlohn, Nachlass, USt und Bieterkommentar.
     */
    public function test_reads_bid_traits_and_totals(): void {
        $boq = $this->parser->parse($this->sample());
        $byRef = [];
        foreach ($boq->getItems() as $item) {
            $byRef[$item->getReference()] = $item;
        }

        $declined = $byRef['001.0060'];
        $this->assertTrue($declined->isNotOffered());
        $this->assertTrue($declined->isHourlyItem());
        $this->assertFalse($declined->expectsUnitPrice());

        $free = $byRef['001.0070'];
        $this->assertTrue($free->hasFreeQuantity());
        $this->assertSame('19.00', $free->getVatRate());
        $this->assertSame('2.500000', $free->getDiscountPercent());
        $this->assertSame('Ausführung nur bei frostfreier Witterung', $free->getBidderComment());
        $this->assertSame(GaebAlternativeBidStatus::Modified, $free->getAlternativeBidStatus());

        $this->assertTrue($byRef['001.0010']->expectsUnitPrice());

        $totals = $boq->getTotals();
        $this->assertNotNull($totals);
        $this->assertTrue($totals->hasDiscount());
        $this->assertSame('9700.0000', $totals->getTotalAfterDiscount()?->getAmount());
    }

    /**
     * Addendum heads: a bill of quantity carries several of them side by side,
     * each with its own reason, initiator and status. The bid submission does
     * not repeat them - its schema does not even know COInfo.
     */
    public function test_reads_change_order_heads_and_writes_them_back(): void {
        $orders = $this->parser->parse($this->sample())->getChangeOrders();

        $this->assertCount(2, $orders);
        $this->assertSame('N1', $orders[0]->getNumber());
        $this->assertSame(GaebChangeOrderPhase::Call, $orders[0]->getPhase());
        $this->assertSame(GaebChangeOrderStatus::Filed, $orders[0]->getStatus());
        $this->assertSame(GaebChangeOrderInitiator::Owner, $orders[0]->getInitiator());
        $this->assertSame('Baugrund weicht ab', $orders[0]->getReason());
        $this->assertSame('2026-03-12', $orders[0]->getDate());
        $this->assertSame(GaebChangeOrderInitiator::Contractor, $orders[1]->getInitiator());

        $generator = new GaebDaXmlGenerator;
        $boq = $this->parser->parse($this->sample());

        $award = $generator->generate($boq, GaebPhase::Award, 'EUR', '2026-01-01');
        $this->assertStringContainsString('<COInfo>', $award);
        $this->assertStringContainsString('<COPhase>CallChangOrder</COPhase>', $award);
        $this->assertCount(2, $this->parser->parse($award)->getChangeOrders());

        $bid = $generator->generate($boq, GaebPhase::Bid, 'EUR', '2026-01-01');
        $this->assertStringNotContainsString('<COInfo>', $bid);
    }

    /**
     * Vorbemerkungen stehen in DA XML als `AddText` im Vergabeblock vor dem LV
     * (Fachdokumentation 3.3, 4.4.5); die Schlussbemerkung unter `GAEB` und
     * der Hinweistext im LV gehören nicht dazu.
     */
    public function test_reads_preamble_from_additional_texts_of_the_award(): void {
        $xml = $this->fixture('vorbemerkungen.X83');
        $this->assertSame([], (new GaebSchemaValidator)->validate($xml), 'Die Beispieldatei muss schemavalide sein.');

        $boq = $this->parser->parse($xml);

        $this->assertSame([
            "Vorbemerkungen\nDie Baustelle ist werktags von 7:00 bis 17:00 Uhr zugänglich.\nBaustrom und Bauwasser stellt der Auftraggeber kostenlos bereit.",
            "Baubeschreibung\nZweigeschossiger Massivbau mit Flachdach, Lageplan siehe Skizze:",
        ], $boq->getPreamble());
        $this->assertSame(['note', 'standard'], array_map(static fn ($item): string => $item->getType()->value, $boq->getItems()));
    }

    public function test_reads_bid_comment_permission_of_the_project(): void {
        $this->assertTrue($this->parser->parse($this->fixture('vorbemerkungen.X83'))->isBidCommentPermitted());
        $this->assertNull($this->parser->parse($this->sample())->isBidCommentPermitted());
    }

    /**
     * `BidCommPerm` gehört zum Projekt (`PrjInfo`), nicht zur Position, und
     * wird nur geschrieben, wenn das Dokument es nennt und die Phase es kennt:
     * Das Schema der Angebotsabgabe streicht es aus `PrjInfo`.
     */
    public function test_bid_comment_permission_round_trip(): void {
        $generator = new GaebDaXmlGenerator;
        $validator = new GaebSchemaValidator;

        foreach ([[true, 'Yes'], [false, 'No']] as [$permitted, $value]) {
            $boq = new GaebBoq(
                projectName: 'Kita',
                items: [new GaebItem(reference: '0010', shortText: 'Baugrube ausheben', quantity: '450.000', unit: 'm3')],
                bidCommentPermitted: $permitted,
            );

            $request = $generator->generate($boq, GaebPhase::RequestForBid, 'EUR', '2026-10-22', client: new GaebParty('Stadt Musterstadt', 'Rathausplatz 1', '12345', 'Musterstadt'));
            $this->assertSame([], $validator->validate($request));
            $this->assertStringContainsString("<BidCommPerm>{$value}</BidCommPerm>", $request);
            $this->assertSame($permitted, $this->parser->parse($request)->isBidCommentPermitted());

            $bid = $generator->generate($boq, GaebPhase::Bid, 'EUR', '2026-10-22', contractor: new GaebParty('Musterbau GmbH', 'Werkstraße 5', '12345', 'Musterstadt'));
            $this->assertSame([], $validator->validate($bid));
            $this->assertStringNotContainsString('<BidCommPerm>', $bid);
        }

        $this->assertStringNotContainsString('<BidCommPerm>', $generator->generate($this->parser->parse($this->sample()), GaebPhase::Award, 'EUR', '2026-01-01'));
    }

    public function test_rejects_non_gaeb_xml(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse('<root><foo/></root>');
    }

    /** Hardening: a DOCTYPE is rejected instead of expanding entities. */
    public function test_rejects_doctype_to_prevent_xxe(): void {
        $payload = <<<'XML'
<?xml version="1.0"?>
<!DOCTYPE GAEB [ <!ENTITY xxe SYSTEM "file:///etc/passwd"> ]>
<GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA83/3.3"><Award><BoQ><BoQBody><Itemlist><Item RNoPart="1"><Qty>1</Qty><QU>&xxe;</QU></Item></Itemlist></BoQBody></BoQ></Award></GAEB>
XML;

        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse($payload);
    }

    /** Ein Verzeichnis mit einer Position und dem angegebenen Langtext. */
    private function withDetail(string $detail): string {
        return '<?xml version="1.0" encoding="UTF-8"?><GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA83/3.3"><Award><DP>83</DP><BoQ ID="B1"><BoQBody><Itemlist>'
            . '<Item ID="I1" RNoPart="0010"><Qty>1.000</Qty><QU>m2</QU><Description><CompleteText><DetailTxt>' . $detail . '</DetailTxt></CompleteText></Description></Item>'
            . '</Itemlist></BoQBody></BoQ></Award></GAEB>';
    }

    /** N6-24: Zeilen und Absätze eines fremden Langtexts bleiben Zeilen. */
    #[DataProvider('formattedTexts')]
    public function test_long_text_keeps_its_lines(string $detail, string $expected): void {
        $this->assertSame($expected, $this->parser->parse($this->withDetail($detail))->getItems()[0]->getLongText());
    }

    /** @return array<string, array{string, string}> */
    public static function formattedTexts(): array {
        return [
            'Absätze' => ['<Text><p><span>Eins</span></p><p><span>Zwei</span></p></Text>', "Eins\nZwei"],
            'leerer Absatz' => ['<Text><p><span>Eins</span></p><p/><p><span>Zwei</span></p></Text>', "Eins\n\nZwei"],
            'Umbrüche' => ['<Text><span>Eins</span><br/><span>Zwei</span><br/><br/><span>Drei</span></Text>', "Eins\nZwei\n\nDrei"],
            'Umbruch am Ende des Absatzes' => ['<Text><p><span>Eins</span><br/></p><p><span>Zwei</span></p></Text>', "Eins\nZwei"],
            'mehrere Spans einer Zeile' => ['<Text><p><span>Beton</span><span>C 25/30</span></p></Text>', 'Beton C 25/30'],
            'mehrere Textblöcke' => ['<Text><p><span>Eins</span></p></Text><Text><p><span>Zwei</span></p></Text>', 'Eins Zwei'],
            'eingerückte Datei' => ["<Text>\n  <p>\n    <span>\n  Eins\n    </span>\n  </p>\n</Text>", 'Eins'],
            'alte Dateien dieses Toolkits' => ["<Text><p><span>Eins\nZwei</span></p></Text>", "Eins\nZwei"],
            'Liste' => ['<Text><p><span>Liefern:</span></p><ul><li><span>Tür</span></li><li><span>Zarge</span></li></ul></Text>', "Liefern:\nTür\nZarge"],
        ];
    }

    /** N6-24: Ein `span` ist einzeilig; Zeilen trennt `br`, und der Weg zurück verliert keine. */
    public function test_lines_are_written_as_breaks(): void {
        $text = "Zeile eins\n   eingerückt\n\nAbsatz <zwei>";
        $boq = new GaebBoq(projectName: 'Muster', items: [
            new GaebItem(reference: '0010', shortText: 'Boden', longText: $text, quantity: '1.000', unit: 'm2'),
            new GaebItem(
                reference: '0020',
                shortText: 'Belag',
                longText: "Fabrikat\n" . GaebBoq::complementMarker('60') . "\noder gleichwertig",
                quantity: '1.000',
                unit: 'm2',
                textComplements: [new GaebTextComplement(mark: '60', kind: 'Bidder', body: '.....')],
            ),
        ]);
        $xml = (new GaebDaXmlGenerator)->generate($boq, GaebPhase::RequestForBid, 'EUR', '2026-01-01');

        $this->assertDoesNotMatchRegularExpression('#<span>[^<]*\n[^<]*</span>#', $xml);
        $this->assertStringContainsString('<span>Zeile eins</span><br/><span>   eingerückt</span><br/><br/><span>Absatz &lt;zwei&gt;</span>', (string) preg_replace('/>\s+</', '><', $xml));
        $this->assertSame([], array_map(strval(...), (new GaebSchemaValidator)->validate($xml)));

        $items = $this->parser->parse($xml)->getItems();
        $this->assertSame($text, $items[0]->getLongText());
        $this->assertSame("Fabrikat\n" . GaebBoq::complementMarker('60') . "\noder gleichwertig", $items[1]->getLongText());
    }

    /** Die Kostenart beschreibt sich ohne Absatz darum; mit ihm ist die X52 nicht schemavalide. */
    public function test_cost_types_are_valid(): void {
        $boq = new GaebBoq(
            projectName: 'Muster',
            items: [new GaebItem(reference: '0010', shortText: 'Boden', longText: 'Boden lösen', quantity: '1.000', unit: 'm2')],
            costTypes: [new GaebCostType(key: 'LO', description: 'Lohn', unit: 'h')],
        );
        $xml = (new GaebDaXmlGenerator)->generate($boq, GaebPhase::CalculationData, 'EUR', '2026-01-01');

        $this->assertSame([], array_map(strval(...), (new GaebSchemaValidator)->validate($xml)));
        $this->assertSame('Lohn', $this->parser->parse($xml)->getCostTypes()[0]->getDescription());
    }
}

# GAEB — Datenaustausch am Bau

Umsetzung des **GAEB-Datenaustauschs** (Gemeinsamer Ausschuss Elektronik im
Bauwesen) im Toolkit: Leistungsverzeichnisse, Angebote, Aufträge, Abrechnung und
Mengenermittlung über alle drei Formatfamilien.

## Motivation

GAEB ist im Bauwesen das, was XRechnung in der Fakturierung ist: der
verbindliche Austauschweg zwischen Auftraggeber, Ausschreibungsstelle, Bieter
und ausführendem Unternehmen. Öffentliche Auftraggeber schreiben ihn über die
Vergabehandbücher (VHB/HVA) vor; die Kette **Leistungsverzeichnis → Angebot →
Auftrag → Aufmaß → Abrechnung** läuft vollständig über GAEB-Dateien.

Anders als bei XRechnung gibt es nicht _ein_ Format, sondern drei Generationen,
die im Feld **gleichzeitig** in Gebrauch sind — ältere Vergabesoftware liefert
bis heute GAEB 90.

## Die drei Formatfamilien

| Familie         | Dateiendung    | Aufbau                                    | Enum                   |
| --------------- | -------------- | ----------------------------------------- | ---------------------- |
| **GAEB DA XML** | `.X8x`, `.X3x` | XML, schemavalidierbar (3.1 / 3.2 / 3.3)  | `GaebFormat::DaXml`    |
| **GAEB 2000**   | `.p8x`         | Satzorientiert, Zeilenart + feste Spalten | `GaebFormat::Gaeb2000` |
| **GAEB 90**     | `.d8x`         | Satzorientiert, 80 Zeichen je Satz        | `GaebFormat::Gaeb90`   |
| **DA11**        | `.d11`         | Mengenermittlung, 80 Zeichen je Satz      | `GaebFormat::Da11`     |

Die **DA11** ist die Mengenermittlung der GAEB-90-Welt und die direkte
Vorfahrin der X31: Ab Stelle 13 ist ihre Zeile Zeichen für Zeichen derselbe
Satz, den die X31 in ihrem `QTakeoff`-Attribut trägt. Beide Formate teilen sich
deshalb den Satzleser — was in einem stimmt, stimmt im anderen.

Die Familie wird **aus dem Inhalt** bestimmt, nicht aus der Endung
([`GaebFormatDetector`](../../src/Helper/Gaeb/GaebFormatDetector.php)) — Dateien
werden in der Praxis umbenannt, weitergeleitet und in ZIPs gepackt. Die Codepage
(CP850, CP1252, UTF-8) wird ebenfalls erkannt.

> **Unterbeschreibungen tragen eigene Texte.** In GAEB 90 eröffnet die
> **Zeilenart 24** eine Unterbeschreibung (bis zu 99 je Position, mit eigener
> Nummer, Menge und Einheit, aber ohne Preis) — und die folgenden Kurz- und
> Langtextsätze gehören **ihr**, nicht mehr der Position. Wer das übersieht,
> überschreibt den Positionstext: „Einfachfenster Kiefer" kam so als
> „Schlußbeschichtung AK-Lackfarbe" an. In den Referenzdateien betrifft das
> jede fünfte Position.

> **Spaltenformate immer mit `mb_substr` lesen.** Ein Umlaut in einem Textfeld
> ist in CP850 ein Byte, nach der Umwandlung nach UTF-8 aber zwei — mit `substr`
> verschiebt sich ab dem ersten „ß" jede Folgespalte. Das ist im Toolkit
> mehrfach als Fehler aufgetreten und in allen Satzparsern korrigiert.

## Austauschphasen

Die Phase steht in der Datei bzw. in der Endung und bestimmt, **welche Felder
gefüllt sein müssen**. [`GaebPhase`](../../src/Enums/GaebPhase.php) kennt 22
Phasen und beantwortet die vier Fragen, die den Unterschied ausmachen:

| Phase          | Bedeutung                          | Texte | Mengen | Preise |
| -------------- | ---------------------------------- | :---: | :----: | :----: |
| `X31`          | Mengenermittlung (REB-Aufmaß)      |   –   |   –    |   –    |
| `X80`          | Kostenanschlag                     |   ✓   |   ✓    |   ✓    |
| `X81`          | Leistungsbeschreibung              |   ✓   |   ✓    |   –    |
| `X82`          | Kostenanschlag mit Mengen          |   ✓   |   ✓    |   ✓    |
| `X83`          | Angebotsaufforderung               |   ✓   |   ✓    |   –    |
| `X84`          | Angebotsabgabe                     |   ✓   |   ✓    |   ✓    |
| `X85`          | Nebenangebot                       |   ✓   |   ✓    |   ✓    |
| `X86`          | Auftragserteilung                  |   ✓   |   ✓    |   ✓    |
| `X87`          | Abrechnung                         |   ✓   |   ✓    |   ✓    |
| `X89` / `X89B` | Nachtrag / Nachtragsangebot        |   ✓   |   ✓    |   ✓    |
| `X83Z`/`X84Z`  | Zeitvertrag (Aufforderung/Angebot) |   ✓   |   ✓    |  (✓)   |
| `X50`–`X52`    | Kostenermittlung nach DIN 276      |   ✓   |   ✓    |   ✓    |
| `X93`–`X97`    | Handel (Preisanfrage bis Auftragsbestätigung) |   ✓   |   ✓    |   ✓    |

`carriesTexts()`, `carriesQuantities()`, `carriesPrices()` und
`isBillOfQuantity()` steuern damit den Preflight: Ein X84 **ohne** Preise ist
unvollständig, ein X83 **mit** Preisen verrät den Bieterpreis vor Fristende.

### Was welche Phase überhaupt kennt

Die Phasenschemata unterscheiden sich nicht nur in Kleinigkeiten — was in der
einen Pflicht ist, existiert in der anderen gar nicht. Das Enum beantwortet das,
statt es über den Generator zu verteilen:

| Element | X81 | X82 | X83 | X84 | X85 | X86 | X87 | Methode |
| ------- | :-: | :-: | :-: | :-: | :-: | :-: | :-: | ------- |
| `CTR` (Auftragnehmer) | – | – | – | ✓ | ✓ | ✓ | ✓ | `carriesContractor()` |
| `OWN` (Auftraggeber) | – | – | ✓ | – | – | **P** | **P** | `carriesClient()` / `requiresClient()` |
| `COInfo` (Nachtragskopf) | – | – | ✓ | – | – | ✓ | ✓ | `carriesChangeOrderHead()` |
| `CONo` an der Position | ✓ | ✓ | ✓ | – | – | ✓ | ✓ | `carriesItemChangeOrder()` |
| `NotOffered` | – | – | – | ✓ | – | – | – | `carriesNotOffered()` |
| `UP`/`IT`/`Markup` | ✓ | ✓ | – | ✓ | ✓ | ✓ | ✓ | `carriesPrices()` |

**P** = Pflicht. Vor der Angebotsabgabe ist der Bieter unbekannt, deshalb kennen
die Schemata von X81 bis X83 den `CTR` nicht einmal; umgekehrt ist eine
Auftragserteilung ohne Auftraggeber keine.

Die **Vergabeart** (`Cat`, `GaebAwardCategory`) steht in X83, X86, X87 und den
Zeitvertragsphasen. Elf Werte in 3.3, zehn in 3.2 — die Innovationspartnerschaft
kam später (`existsIn()`). Zwei Paare sehen sich ähnlich und sind es nicht:
`SelectCall`/`SelectCallPostOpen` und `NegProc`/`NegProcOpen` unterscheiden sich
darin, ob ein **Teilnahmewettbewerb** vorausging — das ändert Fristen und
Bieterkreis, ein Zusammenlegen wäre ein Rechtsfehler, keine Vereinfachung. Das
Vokabular ist VOB-zentriert: Verfahren, die die UVgO kennt (Verhandlungsvergabe,
Direktauftrag), haben hier keinen Wert.

**Andere Wurzelblöcke, anderer Aufbau.** Nicht jede Phase hängt unter `Award`:

| Phasen | Wurzelblock | Stand |
| ------ | ----------- | ----- |
| X80–X87, X52 | `Award` | lesen + schreiben |
| X31 | `QtyDeterm` | lesen + schreiben |
| X83Z–X86ZR (Zeitvertrag) | `Award`, **ohne** `PrjInfo` | lesen + schreiben |
| X50/X51 (Kostenermittlung) | `ElementalCosting` | lesen + schreiben; Schemaprüfung eingeschränkt |
| X89/X89B (Rechnung) | `Invoice` | lesen + schreiben |
| X93–X97 (Handel) | `Order` | lesen + schreiben |

Was geschrieben werden kann, beantwortet `GaebPhase::isWritableAsDaXml()`. Wo
es nicht geht, wirft der Schreiber eine Ausnahme mit Begründung, statt eine halb
richtige Vergabedatei abzuliefern — bei einer Ausschreibung ist eine klare
Absage besser als eine Datei, die die Vergabestelle zurückweist.

**Zeitvertrag (X83Z–X86ZE):** umgesetzt. Er dreht die gewohnte Reihenfolge um —
und das ist der Grund, warum man ihn nicht als LV-Variante bauen kann:

| Phase | Was die Position trägt |
| ----- | ---------------------- |
| `X83Z` Aufforderung | Einheit, **Listenpreis**, Langtext, `BidUpDownReq` — auch je Gruppe |
| `X84Z` Angebot | **nur** `BidUpDownPct` — ein Prozentsatz, sonst nichts |
| `X86ZR` Rahmenauftrag | wie 83Z, dazu den vereinbarten Prozentsatz |
| `X86ZE` Einzelauftrag | **Menge** und `WICNo` (Verweis ins Mutter-LV), kein Text |

Der Auftraggeber preist also vor, der Bieter antwortet mit **einer Zahl**, und
die Menge entsteht erst beim Abruf. Entsprechend gibt es im Zeitvertrag keine
Gruppensummen (ohne Menge nichts zu summieren), keinen Textumfang und keine
Länderkennung an den Parteien; Angebot und Einzelauftrag nennen den Auftraggeber
allein über die Vergabenummer. Die Baustelle (`CnstSite`) ist Pflicht und braucht
eine Anschrift — sie wird als `site` übergeben, nicht erfunden.

`GaebAwardCategory` (Vergabeart, im Zeitvertrag auf vier Werte begrenzt) und
`GaebFrameworkAgreement` (Laufzeit, Auf-/Abgebot, Mindestwerte) tragen den Kopf.

**Rechnung (X89/X89B):** umgesetzt. Sie hängt unter `Invoice` statt unter
`Award` und unterscheidet sich in zwei Punkten von jeder anderen Phase
(Fachdokumentation 8.1.1): Sie muss die **steuerlichen Pflichtangaben** tragen,
und **ihren Aufbau gibt nicht GAEB vor, sondern der Auftraggeber** — der
Standard liefert nur die Liste der 20 möglichen Anteilsarten
(`GaebInvoiceShareType`), die Bezeichnungen kommen mit der Auftragserteilung.
Die Reihenfolge der Anteile *ist* ihre Rechenreihenfolge und wird unverändert
geschrieben.

Drei Eigenheiten, die man sonst falsch baut:

1. Die Rechnung nennt die **abgerechnete** Menge (`BillQty`), nicht die
   beauftragte — `Qty` ist dort unzulässig.
2. Betrag und Prozentsatz eines Anteils stehen im Schema **zur Wahl**: Ein
   Anteil ist auf genau eine Art definiert.
3. **X89B ist keine Rechnung** im Sinne des Handelsrechts. Die rechnungs­
   begründende Unterlage verweist über `RefInvoiceNo` auf die Rechnung, zu der
   sie gehört, statt eine eigene Nummer zu führen.

Abzüge tragen ihr Vorzeichen im **Typ**, nicht in der Zahl
(`reducesAmount()`); eine Gegenforderung kehrt es um (`lowersTotal()`).

**Kostenermittlung (X50/X51):** umgesetzt. Sie beschreibt nicht, was zu tun
ist, sondern was es kosten soll — gegliedert nach **Kostengruppen** statt nach
Gewerken, und verschachtelt: Eine Kostengruppe enthält Untergruppen, diese
Bauelemente. Der `ECType` sagt, wie fest die Zahlen sind: von der
Kostenschätzung in der Vorplanung bis zur Kostenfeststellung nach geprüfter
Schlussrechnung (`isActual()`).

Zwei Eigenheiten:

- **Ein früher Kennwert ist eine Spanne, keine Zahl.** `UPFrom`/`UPAvg`/`UPTo`
  tragen sie; `hasPriceRange()` fragt sie ab. Diese Ehrlichkeit gehört mit
  übertragen, statt sie auf einen Mittelwert einzudampfen.
- **Zwei Bauformen.** `.2` schreibt den Elementbezeichner auf jeder Ebene voll
  aus (`300`, `310`, `314` — die übliche Form für DIN 276), `.1` gibt nur den
  Teil der eigenen Ebene und überlässt das Zusammensetzen dem Leseprogramm. Der
  Validator erkennt die Form am Inhalt (`EleNo` gegen `ElePart`).

> **Kostengruppen in GAEB 90 gibt es nicht als Norm.** Die Zeilenarten **70–89
> sind laut „Freiem GAEB Buch" ausdrücklich für individuelle Informationen
> freigegeben** — jeder Hersteller belegt sie anders (MWM etwa die 70 mit einer
> alphanumerischen Ordnungszahl). In keiner der GAEB-90-Referenzdateien kommt
> eine Zeilenart 75 vor. Sie fest als Kostengruppe zu lesen hieße, fremde
> Herstellerdaten umzudeuten; das unterbleibt bewusst.

> **Schemaprüfung eingeschränkt:** Die Kostenschemata stapeln **zwei
> `xs:redefine`-Stufen** übereinander (50.2 über 50 über Lib5x). libxml löst das
> nicht auf und meldet stattdessen fehlende Typen — ein Folgefehler, der wie ein
> Dokumentfehler aussieht. Der Validator sagt das deshalb ausdrücklich, statt
> ihn durchzureichen. Für eine formale Prüfung braucht es ein Werkzeug mit
> vollständiger XSD-Unterstützung (z. B. den GAEB-XML-Checker).

**Handel (X93–X97):** umgesetzt. Diese Phasen laufen **neben** der Vergabe: Der
Unternehmer fragt beim Händler Preise an (X93), erhält ein Angebot (X94),
bestellt (X96) und bekommt eine Bestätigung (X97). Das Dokument trägt deshalb
kein Leistungsverzeichnis, sondern eine Bestellung — identifiziert wird über
die **Artikelnummer**, nicht über eine Ordnungszahl, und der Liefertermin hängt
an der Zeile, weil eine Lieferung selten auf einmal kommt. Das Gewicht reist
mit: Fracht wird danach berechnet.

Der Lieferant nennt zusätzlich **Steuer- und Handelsregisternummer**, der Kunde
nur seine Anschrift. Beide Elemente müssen beim Lieferanten **dastehen**, ihr
Inhalt darf aber leer sein — und das muss er können: Ein Einzelunternehmer oder
Kleingewerbetreibender ohne Eintrag hat schlicht keine Handelsregisternummer.
Ein `<RegNo/>` ohne Inhalt ist deshalb korrekt, nicht nachlässig; das Weglassen
des Elements wäre der Fehler.

Die Preisanfrage fragt *ohne* Preis; erst das Angebot nennt einen
(`carriesPrices()`).

**Rücklauf lesen:** `GaebReader::readOrder()` (bzw.
`GaebDaXmlParser::parseOrder()`) liest ein Handelsdokument in `GaebOrder`.
Gedacht ist es für die Antworten des Händlers (Fachdokumentation 3.3, Kap. 9):
das **Preisangebot X94** auf die Preisanfrage X93 und die
**Auftragsbestätigung X97** auf die Bestellung X96. X94 ist also *kein* Rücklauf
zur Bestellung, sondern zur Anfrage; Lieferschein (X98) und Händlerrechnung
(X99) sind in 3.3 noch Beta und werden nicht gelesen. Alle vier Phasen teilen
sich den Aufbau (`tgOrder`; die Schemata DA94 und DA97 unterscheiden sich nur
im `DP`), deshalb liest derselbe Weg auch X93 und X96. `read()` liefert für ein
Handelsdokument nur Kopf und Phase, keine Zeilen.

Jede Phase vergibt ihre eigene Nummer in `OrderInfo`, eine Antwort wiederholt
die, auf die sie sich bezieht:

| Element | Nummer | vergeben in | Getter |
| ------- | ------ | ----------- | ------ |
| `InquiryNo` | Anfragenummer | X93 | `getInquiryNo()` |
| `OfferNo` | Angebotsnummer | X94 | `getOfferNo()` |
| `PartNo` | Bestellnummer | X96 | `getOrderNo()` |
| `OrderConfNo` | Auftragsbestätigungsnummer | X97 | `getOrderConfirmationNo()` |

Zwei Dinge an der Zeile verfälschen sonst still den Abgleich: `PriceBasis`
(`getPriceBasis()`) sagt, für wie viele Einheiten der Preis gilt — Schrauben
kosten 14,90 je **100** Stück —, und `OrderItem/@ID` (`getExternalId()`) kommt in
der Antwort mit der Kennung der Bestellung zurück. `CatalogArtNo` steht im
Schema in einer optionalen Sequenz; fehlt sie, kennzeichnet `ArtNo` die Zeile.

Zwei Fallen stecken in den Sequenzen selbst: **Nummer und Status eines
Nachtrags sind eine Pflichtgruppe** (`<xs:sequence minOccurs="0">` mit beiden
Kindern erforderlich) — eine Nachtragsnummer ohne Status ist nicht darstellbar,
weshalb der Schreiber „erkannt" einsetzt, wenn das Dokument keinen nennt. Und
**die Preise stehen vor der Beschreibung**, nicht dahinter; jede Gruppe einer
Preisphase muss außerdem ihre Summe nennen.

> **Fallstrick:** `X31` ist zwar eine Phase, trägt aber **kein** Leistungs­ver­zeichnis
> — deshalb `carriesQuantities() === false`. Als die X31 dem Enum hinzugefügt
> wurde, verlangte der Preflight zunächst Menge und Einheit wie im LV und ließ
> jeden Aufmaß-Import scheitern.
>
> **Codes enden nicht immer auf Ziffern:** `fromCode()` schneidet nur ein
> führendes `X`/`D`/`P` ab — `89B`, `86ZR` und `84Z` behalten ihre Buchstaben.

### Vorbemerkungen und Bieterkommentar

Vorbemerkungen und Baubeschreibung stehen in DA XML als **zusätzliche Texte**
(`AddText`) im Vergabeblock vor dem LV (Fachdokumentation 3.3, 4.4.5; so auch in
den BVBS-Prüfdateien). `GaebBoq::getPreamble()` liefert sie wie bei GAEB 90
(T0/T1/T9) als einen Text je Block, einen Absatz je Zeile; eingebettete Grafiken
bleiben draußen. Nicht dazu gehören die Schlussbemerkungen (`AddText` direkt
unter `GAEB`) und die Hinweistexte (`Remark`) im LV, die als Einträge vom Typ
`Note` gelesen werden.

Ob der Bieter kommentieren darf, steht **nicht an der Position**, sondern im
Projektkopf: `PrjInfo/BidCommPerm` (Lib 3.3, `tgPrjInfo`; in allen Prüf- und
Musterdateien dort). `GaebBoq::isBidCommentPermitted()` liefert `true`/`false`
oder `null`, wenn die Datei nichts sagt. Geschrieben wird es nur, wenn das
Dokument es nennt und die Phase es kennt (`carriesBidCommentPermission()`):
Das Schema der Angebotsabgabe (X84) und der Rechnung streicht es aus `PrjInfo`.

## Architektur

Lesen und Schreiben laufen je über **eine** Naht, hinter der die Familien
austauschbar sind:

```text
GaebReader                     GaebWriter
 ├── GaebDaXmlParser            ├── GaebDaXmlGenerator
 ├── Gaeb2000Parser             ├── Gaeb2000Generator
 ├── Gaeb90Parser               ├── Gaeb90Generator
 └── Da11Parser  ──┐        ┌── └── Da11Generator
        ↓          └ GaebTakeoffRecord ┘      ↑
              GaebBoq (Entität)
```

- **[`GaebReader`](../../src/Parsers/GaebReader.php)** erkennt Familie und
  Codepage, wählt den Parser und liefert immer eine `GaebBoq` — Aufrufer
  brauchen die Familie nicht zu kennen.
- **[`GaebWriter`](../../src/Generators/GaebWriter.php)** schreibt in die
  gewünschte Zielfamilie und gibt ein **Verlustprotokoll** zurück: GAEB 90 kennt
  keine Katalogzuordnungen, GAEB 2000 keine BIM-GUIDs. Was beim Herunterschreiben
  wegfällt, wird benannt statt still fallengelassen. `content` liegt in der
  Codepage der Familie (GAEB 90 und DA11: CP850, GAEB 2000: Windows-1252, DA XML:
  UTF-8); Zeichen, die sie nicht kennt, stehen als Fragezeichen in der Datei und
  im Protokoll.
- **Ordnungszahlen** folgen dem Verzeichnis: Die OZ-Maske der Quelle
  (`GaebBoq::getOrdinalMask()`) bleibt, sonst ergibt sie sich aus Stufenzahl und
  Breite. GAEB 90 und DA11 fassen 9 Stellen in 4 Gruppenstufen, GAEB 2000 14 in 5.
  Passt eine Ordnungszahl nur ohne führende Nullen, steht das im Protokoll; passt
  sie gar nicht, wirft der Schreiber eine `InvalidArgumentException` — gekürzt
  zeigte sie auf eine andere Position.
- **`GaebBoq::getWarnings()`** nennt, was der Leser von GAEB 90 und GAEB 2000
  nicht deuten konnte (Feld ohne Zahl, abgebrochene Datei, Preis ohne Position).
  Eine zweite Position unter derselben Ordnungszahl lehnt der GAEB-90-Leser ab.
  Bei DA XML und GAEB 2000 steht dort auch eine Währung, die kein bekannter Code
  ist, und eine fehlende, sobald die Datei Beträge nennt; gelesen wird dann in
  Euro. Dasselbe liefern `GaebOrder::getWarnings()` und `GaebCosting::getWarnings()`;
  GAEB 90 kennt keine Währung, der Aufrufer nennt sie dem Leser.
- **Namensraum mit Präfix** (`<g:GAEB xmlns:g="…">`) lesen Formaterkennung,
  Parser und Schemaprüfung wie die Schreibweise ohne Präfix.
- **[`GaebSchemaValidator`](../../src/Validators/GaebSchemaValidator.php)** prüft
  DA-XML gegen die mitgelieferten Schemata (siehe unten).

### Entitäten

| Klasse                        | Trägt                                                         |
| ----------------------------- | ------------------------------------------------------------- |
| `GaebBoq`                     | Kopf, Währung, Parteien, Gliederung, Kataloge                 |
| `GaebSection`                 | Gliederungsstufe (Los, Titel, Gewerk) inkl. `externalId`      |
| `GaebItem`                    | Position: Menge, Einheit, `Money`-Preise, Zuordnungen, Aufmaß |
| `GaebSubDescription`          | Untergliederte Leistungsbeschreibung                          |
| `GaebTextComplement`          | Bieterergänzung (Lücke im Text, vom Bieter zu füllen)         |
| `GaebUpComponent`             | Einheitspreisanteil (Lohn, Material, Gerät, Sonstiges)        |
| `GaebCatalog` / `…Assignment` | Katalog und Zuordnung (siehe DIN 276)                         |
| `GaebQuantitySplit`           | Teilmenge mit eigener Zuordnung                               |
| `GaebTakeoffLine`             | Aufmaßzeile nach REB                                          |
| `GaebTotals`                  | Summenblock                                                   |

### Zuschlagspositionen

Eine Zuschlagsposition trägt keine eigene Leistung, sondern erhöht den Preis
anderer. Welche das sind, sagt `MarkupType` — und davon hängt der Betrag ab, denn
derselbe Satz auf eine andere Grundlage ist ein anderer Betrag:

| Wert | Bemessungsgrundlage |
| ---- | ------------------- |
| `AllInCat` | alle Positionen der Gruppe, in der die Zuschlagsposition steht |
| `IdentAsMark` | Positionen mit gleichem Zuschlagskennzeichen |
| `ListInSubQty` | die unter `MarkupSubQty` aufgeführten Teilmengen |

Nur bei `AllInCat` folgt die Grundlage aus dem Dokumentaufbau
(`derivesBaseFromStructure()`); dort rechnet `GaebCalculator::markupBase()` sie
aus der Gruppe — **ohne die Zuschlagspositionen selbst**, denn ein Zuschlag auf
einen Zuschlag würde sich aufschaukeln. Die beiden anderen Arten nennen ihre
Grundlage im Dokument, sie wird von dort übernommen statt geraten.

In den Auftragsphasen verlangt das Schema beides: `ITMarkup` (die Grundlage) und
`IT` (den Betrag). Ein Satz ohne Grundlage sagt nichts aus.

**Preise sind `Money`** (`CommonToolkit\ValueObjects\Money`) mit Skala 4 — GAEB
rechnet Einheitspreise auf ein Zehntelcent genau, `float` würde beim Aufsummieren
langer Verzeichnisse abweichen.

> **`documentTotal()` summiert direkt über die Positionen**, nicht über die
> Gliederung. Jede `d84` ohne Titelstruktur hat Positionen ohne übergeordnete
> Gruppe — eine Top-down-Summe verlöre sie stillschweigend.

### Was in die Summe zählt

`documentTotal()`, `sectionTotal()` und `markupBase()` folgen der Art der
Position. Den eigenen Gesamtbetrag einer Position, die nicht mitzählt, liefert
weiter `itemTotal()`:

| Position | in der Summe |
| -------- | ------------ |
| Normal- und Grundposition | ja |
| Bedarfsposition mit Gesamtbetrag (`WithTotal`) | ja |
| Bedarfsposition ohne Gesamtbetrag (`WithoutTotal`) | nein |
| Wahlposition (Alternative) | nein |
| Zuschlagsposition | mit ihrem Zuschlagsbetrag |
| nicht angeboten oder entfallen | nein |

Hat der Auftraggeber entschieden, gilt das: Eine beauftragte Wahl- oder
Bedarfsposition zählt, eine dafür aufgegebene Grundposition nicht
(`GaebItem::isCommissioned()`, gelesen aus `Accepted` und `ProvisAccpt`). In den
Rechnungsphasen zählt jede Position, denn dort steht nur Ausgeführtes. Die Phase
kommt aus dem Dokument; wer es in einer anderen schreibt, gibt sie als letzten
Parameter mit.

Nicht in der Summe berücksichtigt sind Angaben an einer Gliederungsstufe: Nachlass
(`afterDiscount()`), Pauschale (`TotalLSUM`) und eine ganze Stufe als
Wahlausführung (`ALNBSerNo`). Eine X84 nennt die Art der Position nicht; ihre
Summe stimmt nur mit den Arten aus der zugehörigen X83.

## Katalogzuordnung und DIN 276

Warum werben AVA-Anbieter durchgängig mit „DIN 276 integriert"? Weil GAEB dafür
einen eigenen, **universellen** Mechanismus hat: die Katalogzuordnung
(`CtlgAssign`). Eine Position verweist auf einen Katalog und einen Schlüssel
darin — das trägt gleichermaßen

- die **Kostengruppe nach DIN 276** (Ausgaben 1981 bis 2018, `GaebCatalogType`),
- den **Leistungsbereich** (STLB-Bau),
- **Gebäude/Bauteil**, **Kostenträger**, **Ort**,
- die **BIM-GUID** zur Verknüpfung mit dem Bauwerksmodell.

Zuordnungen hängen an Gliederungsstufen _und_ an Positionen, und über
`QtySplit` auch an **Teilmengen** einer Position: 60 % einer Betonleistung auf
KG 331, 40 % auf KG 333. Genau daraus entsteht die Kostenverfolgung, die
Bauherren erwarten.

Die Phasen **X50–X52** (Kostenermittlung) sind der Träger dieser Sicht: Sie
transportieren die Kostengliederung ohne vollständiges LV.

## Mengenermittlung (REB-VB 23.003)

Aufmaße kommen als **X31** bzw. `.d11`-Sätze und folgen der Verfahrensbeschreibung
**REB-VB 23.003** der Bundesanstalt für Straßenwesen: 80-Zeichen-Sätze, jeder mit
einer **Formelnummer**, Werten in Millimetern und optionalem Adressverweis, unter
dem das Ergebnis für spätere Sätze abrufbar bleibt.

[`GaebTakeoffCalculator`](../../src/Helper/Gaeb/GaebTakeoffCalculator.php) rechnet
den Formelkatalog nach:

| Nr.  | Formel                                   | Nr.  | Formel                           |
| ---- | ---------------------------------------- | ---- | -------------------------------- |
| `00` | Rechenansatz mit `+`, `-`, `*`, `/`      | `14` | Dreieckspyramidenstumpf          |
| `01` | Dreieck aus Grundseite und Höhe          | `15` | Rechteckpyramidenstumpf          |
| `02` | Dreieck aus zwei Seiten und Winkel       | `20` | Pythagoras                       |
| `03` | Dreieck aus drei Seiten (Heron)          | `21` | Polygonlänge aus Koordinaten     |
| `04` | Rechteck / Quader                        | `22` | Vieleckfläche (Gauß)             |
| `05` | Trapez                                   | `23` | Flächen/Massen aus Querprofilen  |
| `07` | Kreissektor / Zylindersektor             | `25` | Stationierte Trapezprofile       |
| `08` | Kreisringsektor / Hohlzylindersektor     | `30` | Quadratwurzel eines Ansatzes     |
| `09` | Parabelsegment                           | `31` | Arithmetisches Mittel            |
| `10` | Tangenteneck                             | `32` | Quadratisches Mittel             |
| `11` | Kegelstumpfsektormantel                  | `91` | Freie Formel (Ausdruck)          |
| `12` | Kegelstumpfsektor                        |      |                                  |
| `13` | Prisma über Dreieck mit drei Höhen       |      |                                  |

Sechs Eigenheiten prägen die Umsetzung:

1. **Winkel stehen in Gon**, nicht in Grad — 100 Gon sind der rechte Winkel.
2. **Jede Flächenformel wird mit einem Zusatzwert zur Körperformel.** Ein
   Rechteck mit drittem Wert ist ein Quader; das gilt durchgängig und ist in
   `withHeight()` einmal umgesetzt statt je Formel wiederholt.
3. **Neun Formeln laufen über mehrere Sätze** bis zu einem abschließenden `=`:
   der Rechenansatz `00`, beide Koordinatenformeln `21`/`22`, die Profilformeln
   `23`/`25`, die Wurzel `30`, die Mittelwerte `31`/`32` und die freie Formel `91`,
   deren Ausdruck sich über bis zu 20 Zeilen erstrecken darf. Sie werden als Gruppe
   gesammelt und erst beim Abschluss gerechnet. Eine Gruppe **ohne** `=` endet, wo
   eine andere Formel folgt, und wird als unvollständig gemeldet; ohne `=` gelten
   nur ein Mittelwert aus einer einzelnen Zeile und ein einzelner Wert unter `00`
   oder `30`, dem kein Rechenzeichen folgt.
4. **Das Rechenzeichen steht vor seinem Wert**, und weil die Felder rechtsbündig
   sind, liegen Leerzeichen dazwischen (`+ 24300`). `00` und `30` kennen `+`, `-`,
   `*` und `/`, Punkt vor Strich; ein Wert ohne Rechenzeichen wird addiert. Das
   Zeichen des ersten Wertes einer Folgezeile steht hinter dem letzten Feld der
   Zeile davor — der Parser hält es als eigenen Eintrag fest, sonst ginge es
   verloren. In `20` entscheidet es die Richtung: `a + b` gibt die Hypotenuse,
   `c - a` die andere Kathete.
5. **Adressen gelten dokumentweit.** Eine Position darf die Zwischensumme einer
   anderen übernehmen, vorwärts wie rückwärts (REB-VB 23.003, Abschnitt 2.2.6).
   Dafür gibt es `document()`, das ein ganzes Verzeichnis in Dateireihenfolge
   rechnet und die Adressen fortschreibt — `total()` je Position allein kennt nur
   die eigenen Zeilen und die mitgegebenen `results`. Bleibt eine Zeile offen, folgt
   ein weiterer Durchgang mit den Ergebnissen der späteren Zeilen; die Summen
   beginnen dabei jedes Mal von vorn. Kein Ergebnis haben Kreisverweise, der
   Vorwärtsverweis auf eine doppelt vergebene Adresse und das Ende einer Kette von
   mehr als 19 Vorwärtsverweisen. Sie stehen unter `skipped`.
6. **`Z` und `P` schließen eine Summe ab, zählen selbst aber mit.** Wer auf die
   Adresse einer solchen Zeile verweist, bekommt die Summe, nicht das Ergebnis der
   Zeile (REB-VB 23.003, Abschnitt 2.2.4). Die Zwischensumme `Z` umfasst die
   Ergebnisse der Position mit gleichem Zwischensummen-Index seit dem vorigen `Z`
   oder `P`, die Positionssumme `P` alle seit dem vorigen `P`; Hilfswerte bleiben
   außen vor. Bei mehrzeiligen Ansätzen steht das Kennzeichen in der letzten Zeile.
   Eine Zeile mit Kennzeichen, aber ohne Werte, speichert nur die Summe.

Die Koordinatenformeln `21`/`22` nehmen eine unbegrenzte Liste von y/z-Paaren;
ein einzelner Wert am Ende von `getValues()` ist die Dicke `D` und hebt das
Ergebnis eine Dimension höher (Länge → Fläche, Fläche → Volumen). Im Satz steht
sie im ersten Wertbereich der letzten Zeile, vor den Koordinaten. Die Profilformeln `23`/`25`
sind beides Trapezregeln über eine Stationskette
(`R = |Stᵢ − Stᵢ₋₁| · (Fᵢ + Fᵢ₋₁) / 2`) und unterscheiden sich nur darin, woher
die Fläche einer Station kommt: `23` bekommt sie fertig (meist per Adresse aus
einer vorangegangenen `21`/`22`), `25` rechnet sie als Trapez `(a + b)/2 · h`.

Die freie Formel `91` enthält einen Ausdruck aus einer fremden Datei. Er wird
**geparst, nicht ausgeführt** ([`GaebExpression`](../../src/Helper/Gaeb/GaebExpression.php),
rekursiver Abstieg über die vier Grundrechenarten, Potenz und Klammern) — `eval`
würde einer eingelieferten Datei den Prozess öffnen.

> Der Formelkatalog ist gegen die **BVBS-Prüfdatei zur Mengenermittlung** (3.2 und
> 3.3) abgeglichen: Die Mengen aller 14 Positionen stimmen mit dem Musterausdruck
> überein, und keine der 105 Zeilen bleibt übrig. Wo
> eine Formel doch einmal unbekannt ist, meldet der Rechner sie über `skipped` —
> ein falsch geratenes Aufmaß wäre in der Abrechnung teurer als eine fehlende
> Zeile.

Dasselbe gilt für ein **Feld, das der Rechner nicht deuten kann**: Buchstaben, ein
Dezimaltrenner außerhalb der Station von `23`/`25`, ein unlesbarer Faktor, ein
Verweis auf eine Adresse ohne Ergebnis. Die Zeile hat dann keinen Wert — sie zählt
nicht als 0 und nicht mit dem lesbaren Rest — und steht samt Grund unter `skipped`,
ebenso ein gescheiterter Hilfswert und jede Zeile, die auf ihn verweist.

Genauso gemeldet wird, was sich zwar lesen, aber nicht eindeutig rechnen lässt:

- Werte ohne Formelnummer; Kommentarzeilen und Erläuterungen ohne Werte sind Text,
- mehr Werte, als die Formel nimmt (`01`–`15`, `20`, je Zeile auch `23` und `25`),
- ein leeres Feld zwischen den Werten und eine Station ohne Fläche,
- bei mehrzeiligen Ansätzen ein Faktor, der nicht in der ersten, oder ein
  Kennzeichen, das nicht in der letzten Zeile steht.

Fehlt ein Ergebnis in einer Zwischen- oder Positionssumme, hat auch deren Adresse
keins. Wer nur `quantity` und `lines` auswertet, übersieht das. Adressen gelten mit
und ohne führende Nullen als gleich (`1A0`, `0001A0`).

### Satzaufbau

Die feste Spaltenaufteilung des DA11-Satzes gilt in beide Richtungen;
[`GaebTakeoffRecord`](../../src/Helper/Gaeb/GaebTakeoffRecord.php) schreibt sie
zurück:

| Spalte (0-basiert) | Inhalt                                                                        |
| ------------------ | ----------------------------------------------------------------------------- |
| 11                 | Zwischensummen-Index (V)                                                      |
| 12                 | Kennzeichen (` ` Rechenzeile, `*` Kommentar, `H` Hilfswert, `Z` Zwischensumme, `P` Positionssumme, `S` Schätzmenge) |
| 13–21              | Erläuterung (bei Kommentarzeilen 13–68)                                       |
| 22                 | Vorzeichen des Faktors; ohne Faktor ein einfacher Abzug                       |
| 23–28              | Faktor                                                                        |
| 29–30              | Formelnummer                                                                  |
| 31–39              | erster Wert, neun Stellen, rechtsbündig; bei 21/22 die Dicke `D`              |
| 40–67              | vier Felder à 7: eine Stelle Rechenzeichen, sechs Stellen Wert, rechtsbündig  |
| 31–68              | **abweichend bei 91:** der Ausdruck samt `=`                                  |
| 68                 | Rechenzeichen des ersten Wertes der Folgezeile oder `=`                       |
| 69–74              | Adresse                                                                       |

Die Sätze der Prüfdatei überstehen diesen Weg **byteweise** — der schärfste
Nachweis für die Grenzen, weil eine Verschiebung um ein Zeichen dort sofort
auffällt, während sie in der Rechnung lange unbemerkt bliebe.

#### Aufmaß schreiben

X31 und DA11 entstehen aus denselben Sätzen. Was nicht in einen passt, läuft über
mehrere oder wird abgelehnt — gekürzt ergäbe es beim Empfänger still eine andere Menge:

- **Mehrere Sätze:** Die Formeln 00, 21, 22, 30, 31, 32 und 91 laufen über so viele
  Sätze, wie sie brauchen (00 und 91 höchstens 20 Sätze, 30 bis 32 höchstens 100
  Werte). Erläuterung und Faktor stehen im ersten Satz, Kennzeichen, Adresse und `=`
  im letzten, der Zwischensummen-Index in jedem. Ein Wert von sieben bis neun Stellen
  beginnt einen neuen Satz, weil nur das erste Feld so breit ist. Die freie Formel
  wechselt den Satz nur zwischen Zahlen, Adressen, Funktionsnamen und Rechenzeichen.
- **Rechenzeichen:** In den Formeln 00, 20 und 30 steht vor jedem weiteren Wert ein
  Rechenzeichen; ein Wert ohne eigenes bekommt das Plus.
- **Adressen:** Sie legen die Reihenfolge der Sätze innerhalb einer Ordnungszahl fest
  (Abschnitt 2.2.5). Trägt eine Zeile eine Adresse, bekommen die Sätze davor deshalb die
  nächsten freien darunter, nie eine im Dokument vergebene. Zeilen ohne Adresse
  bleiben ohne; dort gilt die Reihenfolge der Datei.
- **Ablehnung:** Zu breite Werte, Faktoren, Adressen und Kennzeichen, zu viele Werte
  für die Formel, leere Werte am Ende und fehlende freie Adressen führen zu einer
  `TakeoffRecordException` (eine `InvalidArgumentException`). `getItem()`, `getRow()`
  und `getField()` nennen Position, Zeile und Feld.
- **Erläuterungen** werden auf ihr Feld gekürzt (9 Stellen, Kommentarzeilen 56); das
  Verlustprotokoll zählt sie und nennt die ersten Stellen.

`GaebTakeoffRecord::split()` liefert die Zeilen einer Rechnung einzeln,
[`GaebTakeoffSheet`](../../src/Helper/Gaeb/GaebTakeoffSheet.php) die Sätze einer Position.

Die DA11-Datei setzt vor genau diesen Satz ihren eigenen Rahmen:

| Spalte (0-basiert) | Inhalt                                        |
| ------------------ | --------------------------------------------- |
| 0–1                | Datenart (`00` Kopfsatz, `11` Rechenansatzzeile) |
| 2–10               | Ordnungszahl (neun Stellen, das Maximum)      |
| 11                 | Zwischensummen-Index (V)                      |
| 12–79              | der Satz von oben                             |

Der Kopfsatz nennt Verfahren (`23.003`), Ausgabe (`2009`), Überschrift und die
**OZ-Maske**, die den Aufbau der Ordnungszahl beschreibt (`1122PPPPI` =
zwei Hierarchiestufen à 2, Position 4, Index 1). Fehlt die Maske, gilt die
Struktur der Ausgabe 1979. Eine Ordnungszahl über neun Stellen passt nicht
hinein — sie wird **gemeldet**, weil eine gekürzte Nummer auf die falsche
Position zeigt.

## Schema-Validierung

Die Schemata liegen — wie im `php-financial-formats` — flach im Paket unter
[`data/gaeb/xsd/`](../../data/gaeb/xsd/):

| Ausgabe                       | `VersDate` | Verwendung                        |
| ----------------------------- | ---------- | --------------------------------- |
| DA XML 3.1 (2007-11, 2009-12) | je Datei   | Altbestand                        |
| DA XML 3.2                    | `2021-05`  | verbreiteter Regelfall            |
| DA XML 3.3                    | `2021-05`  | aktuell; X31 abweichend `2023-01` |

Flache Ablage ist **zwingend**: Die Schemata nutzen `xs:redefine` mit relativen
Pfaden; eine Unterordnerstruktur bricht die Auflösung. Der Validator ermittelt
die Ausgabe aus dem Namensraum, behandelt den 3.1-Sonderfall (`…/200407`) und
wählt anhand von `VersDate` das passende Schema.

> Beim Erzeugen gilt: `@ID` ist an `tgItem` und `tgBoQCtgy` **Pflicht**
> (`use="required"`), `Cur` gehört in den Kopf, und `LblBoQ`, `OutlCompl`
> sowie `BoQBkdn` dürfen nicht fehlen — sonst ist die Datei nicht schemavalide,
> auch wenn sie fachlich vollständig aussieht.

## Verwendung

```php
use ERechnungToolkit\Enums\{GaebFormat, GaebPhase};
use ERechnungToolkit\Parsers\GaebReader;
use ERechnungToolkit\Generators\GaebWriter;
use ERechnungToolkit\Helper\Gaeb\{GaebCalculator, GaebTakeoffCalculator};

// Lesen - Familie und Codepage werden erkannt
$boq = (new GaebReader)->readFile('/pfad/angebot.x84');

echo $boq->getPhase()?->label();
echo (new GaebCalculator)->documentTotal($boq)->format();

// Aufmaß nachrechnen - dokumentweit, damit Adressverweise zwischen
// Positionen aufgehen
foreach ((new GaebTakeoffCalculator)->document($boq) as $reference => $survey) {
    // ['quantity' => 51.3, 'lines' => 4, 'skipped' => [], 'results' => [...]]
}

// Schreiben - Verlust beim Formatwechsel wird protokolliert
$result = (new GaebWriter)->write($boq, GaebFormat::Gaeb90, GaebPhase::RequestForBid);
file_put_contents('/pfad/anfrage.d83', $result['content']);
foreach ($result['losses'] as $loss) {
    // z. B. "3 Positionen tragen Katalogzuordnungen (z. B. Kostengruppen), die entfallen."
}
```

## Referenzdateien

Die Konformitätstests laufen gegen echte Dateien (GAEB-Musterdateien,
`gaeb-online.de`, BVBS-Prüfdateien). Sie liegen **außerhalb** des Repos unter
`~/gaeb-referenz/` (überschreibbar per `GAEB_REFERENCE_DIR`), weil ihre
Weitergabe lizenzrechtlich nicht geklärt ist: kostenfrei beziehbar heißt nicht
weiterverteilbar. Fehlen sie, **überspringt** `GaebConformanceTest` die
betroffenen Fälle, statt zu scheitern — die Suite bleibt ohne die Dateien
lauffähig.

**Woher man sie bekommt, steht in [referenzmaterial.md](referenzmaterial.md)**:
Bezugsquellen je Datei, erwartete Ordnerstruktur und
`scripts/fetch-gaeb-reference.sh` für die stabil verlinkbaren Teile. Die
Schemata sind der einzige mitgelieferte Teil — ohne sie könnte das Toolkit
nichts validieren.

## Status / offen

- [x] Formaterkennung (Inhalt + Codepage) über alle drei Familien
- [x] Parser DA XML 3.1–3.3, GAEB 2000, GAEB 90
- [x] Generatoren aller drei Familien + `GaebWriter` mit Verlustprotokoll
- [x] `GaebPhase` (22 Phasen) mit Feldsemantik für den Preflight
- [x] Kataloge, Katalogzuordnungen, Teilmengen (DIN 276, STLB, BIM)
- [x] `Money` für alle Preise, Summen direkt über die Positionen
- [x] XSD-Validierung inkl. Ausgabenwahl über `VersDate`
- [x] REB-Aufmaß: **vollständiger Formelkatalog** (00–15, 20–23, 25, 30–32, 91)
- [x] Mehrzeilige Formelgruppen, dokumentweite Adressverweise, Gon
- [x] Round-Trip GAEB 2000 ohne Verlust
- [x] X31-Export (schemavalide, mengengleich) über `GaebTakeoffRecord`
- [x] DA11-Datei lesen und schreiben (`.d11`) inkl. OZ-Maske und Verlustprotokoll
- [x] Phasengetreues Schreiben X80–X87 (alle acht schemavalide, je Phase geprüft)
- [x] Nachtragskopf `COInfo` (Phase, Ersteller, Begründung, Datum)
- [x] Zuschlagsarten mit Bemessungsgrundlage und Zuschlagsrechnung
- [x] Vergabeart `Cat` als Enum (11 Werte, versionsabhängig, Zeitvertragsfilter)
- [x] Zeitvertrag schreiben (X83Z/X84Z/X86ZR/X86ZE, alle vier schemavalide)
- [x] Kostenermittlung X50/X51 schreiben (beide Bauformen, Preisspannen)
- [x] X50/X51 lesen (`GaebCostingParser`, Bauform am Inhalt erkannt)
- [x] GAEB 90: Unterbeschreibungen (Zeilenart 24) inkl. Textzuordnung
- [x] Rechnung X89/X89B schreiben (`Invoice`: Kopf, Ersteller, Empfänger, 20 Anteilsarten)
- [x] Handel X93–X97 schreiben (`Order`: Artikelnummern, Liefertermine, Gewichte)
- [x] Handel lesen, vor allem den Rücklauf X94/X97 (`GaebReader::readOrder()`), Bestellnummer `PartNo`, Preiseinheit
- [x] Vorbemerkungen aus DA XML (`AddText` im Vergabeblock) und Freischaltung des Bieterkommentars (`BidCommPerm`)
- [x] Export-Guard: GAEB-widrige Nachtragsnummern werden benannt statt geschrieben
- [ ] GAEB-90-Feinwerk: Zeilenart 24, Zuschläge, Lose, T0/T1/T9
- [ ] `MarkupType`-Semantiken, `COPhase`/`COInfo` auf Kopfebene

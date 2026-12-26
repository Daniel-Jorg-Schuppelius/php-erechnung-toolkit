<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebTakeoffCalculator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebTakeoffLine};
use InvalidArgumentException;

/**
 * Evaluates a quantity survey after REB-VB 23.003.
 *
 * GAEB puts the arithmetic of the reading side above the delivered figure: who
 * can compute, computes, and the own result counts. This class does that for
 * the formulas whose rule is unambiguous - areas, volumes, means, the free
 * formula and the plain calculation - and refuses the rest by name instead of
 * guessing. A survey that silently returns a wrong quantity is worse than one
 * that says which line it could not evaluate.
 *
 * Two conventions of the format decide the result:
 *
 * - **Values carry three decimals.** `12330` is 12,330 - metres, not millimetres.
 *   They are written without a separator, so `4,600` is no value but a mistake;
 *   only the station of a cross section may carry one (REB-VB 23.003, 2.2.2.2).
 * - **Angles are given in gon**, not degrees: 400 gon make a full circle.
 *
 * A line with a field that is neither a number nor the address of a computed
 * line has no result: it is left out and named under `skipped`, with the cause.
 * So is every line that refers to it.
 *
 * A line marked as a comment carries no arithmetic, a helper value (`H`) is
 * addressable but stays out of the total, and the factor multiplies its line -
 * a negative one subtracts, which is how a door is taken out of a wall.
 *
 * A line marked `Z` or `P` counts like any other, but its address stands for the
 * sum it closes, not for its own result (REB-VB 23.003, edition 2009, 2.2.4):
 *
 * - `Z`, subtotal: the results of the item with the same subtotal index since the
 *   last `Z` or `P`. Helper values are left out.
 * - `P`, sum of the item: its results since the last `P`, whatever their index.
 *
 * Such a line may have no values at all; then it only stores the sum (2.2.7).
 *
 * A reference may point forwards as well as backwards (2.2.6). Lines that wait for
 * a later one are computed in a further run; a circle never gets a result.
 */
final class GaebTakeoffCalculator {
    /** Values and factors are integers with three implied decimals. */
    private const VALUE_SCALE = 1000;

    /** Formulas whose values run across several records, closed by `=`. */
    private const MULTI_LINE = ['00', '21', '22', '23', '25', '30', '31', '32', '91'];

    /** Formulas with an operator between their values (REB-VB 23.003, 2.1.3 and table 1). */
    private const WITH_OPERATORS = ['00', '30'];

    /** Arithmetic and root mean square: one line on its own is complete without the `=`. */
    private const MEANS = ['31', '32'];

    /**
     * Runs over a survey at most. A chain of forward references needs one for each
     * link; the limit keeps a file of nothing but such links from taking forever.
     */
    private const MAX_RUNS = 20;

    /** Formulas this class evaluates, with the name the REB catalogue gives them. */
    private const SUPPORTED = [
        '00' => 'Rechenansatz',
        '01' => 'Dreieck aus Grundseite und Höhe',
        '02' => 'Dreieck aus zwei Seiten und eingeschlossenem Winkel',
        '03' => 'Dreieck aus drei Seiten',
        '04' => 'Rechteck oder Quader',
        '05' => 'Trapez',
        '07' => 'Kreissektor, mit Höhe Zylindersektor',
        '08' => 'Kreisringsektor, mit Höhe Hohlzylindersektor',
        '09' => 'Parabelsegment, mit Höhe Parabelsegmentkörper',
        '10' => 'Tangenteneck, mit Höhe Tangenteneckkörper',
        '11' => 'Kegelstumpfsektormantel',
        '12' => 'Kegelstumpfsektor',
        '13' => 'Prisma über Dreieck mit drei Höhen',
        '14' => 'Dreieckspyramidenstumpf',
        '15' => 'Rechteckpyramidenstumpf',
        '20' => 'Pythagoras',
        '21' => 'Geraden aus Koordinaten (Polygonlänge)',
        '22' => 'Unregelmäßiges Vieleck aus Koordinaten (Gauß)',
        '23' => 'Flächen-/Mengenermittlung aus Querprofilen',
        '25' => 'Stationierte Trapezprofile',
        '30' => 'Quadratwurzel',
        '31' => 'Arithmetisches Mittel',
        '32' => 'Quadratisches Mittel',
        '91' => 'Freie Formel',
    ];

    /**
     * Surveys of every item of a document, by ordinal number.
     *
     * A line takes over a subtotal by its address, and that address may well
     * belong to another item. Item by item on their own, such a reference would
     * come up empty. The `results` are those of the whole document.
     *
     * @return array<string, array{quantity: float, lines: int, skipped: list<string>, results: array<string, float>}>
     */
    public function document(GaebBoq $boq): array {
        $items = $boq->getItems();
        $surveys = [];

        foreach ($this->surveys($items, []) as $index => $survey) {
            $surveys[$items[$index]->getReference()] = $survey;
        }

        return $surveys;
    }

    /**
     * Sum of an item's survey, and what could not be evaluated.
     *
     * Addresses are valid across the whole document, not just within the item:
     * a line may take over a subtotal computed under another ordinal number.
     * Pass the `results` of the previous items to make those references work -
     * or use {@see document()}, which does it for a whole bill of quantities and
     * finds the results of later items as well.
     *
     * @param  array<string, float> $carry results of earlier addressed lines
     * @return array{quantity: float, lines: int, skipped: list<string>, results: array<string, float>}
     */
    public function total(GaebItem $item, array $carry = []): array {
        return $this->surveys([$item], $carry)[0];
    }

    /**
     * Surveys of the items, repeated while a line may still be waiting for a
     * later one. Every run starts its sums anew, so nothing counts twice; and as
     * only complete results are stored, a further run adds some but alters none.
     *
     * @param  list<GaebItem>       $items
     * @param  array<string, float> $carry
     * @return list<array{quantity: float, lines: int, skipped: list<string>, results: array<string, float>}>
     */
    private function surveys(array $items, array $carry): array {
        $results = $carry;

        for ($run = 1; ; $run++) {
            $surveys = [];
            $skipped = 0;
            foreach ($items as $item) {
                $survey = $this->survey($item, $results);
                $skipped += count($survey['skipped']);
                $surveys[] = $survey;
            }
            if ($skipped === 0 || $run === self::MAX_RUNS || ($run > 1 && $results == $previous)) {
                break;
            }

            // Was der Aufrufer mitgibt, liegt vor den Positionen und geht deshalb vor. Eine doppelt
            // vergebene Adresse gilt nur rückwärts: Welche spätere Zeile gemeint ist, bliebe geraten.
            $previous = $results;
            $repeated ??= $this->repeatedAddresses($items);
            $results = $carry + array_diff_key($previous, $repeated);
        }

        return array_map(static fn (array $survey): array => [...$survey, 'results' => $results], $surveys);
    }

    /**
     * Addresses that more than one line carries, although each may be given only
     * once (REB-VB 23.003, 2.2.5).
     *
     * @param  list<GaebItem> $items
     * @return array<string, int>
     */
    private function repeatedAddresses(array $items): array {
        $count = [];
        foreach ($items as $item) {
            foreach ($item->getTakeoffLines() as $line) {
                if ($line->getAddress() !== null && !$line->isComment()) {
                    $address = $this->address($line->getAddress()) ?? $line->getAddress();
                    $count[$address] = ($count[$address] ?? 0) + 1;
                }
            }
        }

        return array_filter($count, static fn (int $lines): bool => $lines > 1);
    }

    /**
     * One run over the survey of an item.
     *
     * @param  array<string, float> $results result or sum of every addressed line, carried on
     * @return array{quantity: float, lines: int, skipped: list<string>}
     */
    private function survey(GaebItem $item, array &$results): array {
        $sum = 0.0;
        $counted = 0;
        $skipped = [];

        // Laufende Zwischen- und Positionssumme; null, sobald ein Ergebnis darin fehlt.
        $subtotal = 0.0;
        $itemTotal = 0.0;
        $index = null;

        foreach ($this->calculations($item) as $lines) {
            // Kennzeichen, Index und Adresse eines mehrzeiligen Ansatzes gelten aus seiner letzten Zeile.
            $last = $lines[count($lines) - 1];
            $storesOnly = $this->storesOnly($last);
            $complete = $this->isComplete($lines);
            $value = match (true) {
                $storesOnly => 0.0,
                !$complete => null,
                default => $this->evaluate($lines, $results),
            };

            // Auch ein gescheiterter Hilfswert: die Zeilen, die auf ihn verweisen, fallen mit ihm aus.
            if ($value === null) {
                $skipped[] = $complete
                    ? $this->reason($last, $this->obstacle($lines, $results))
                    : $this->reason($last) . ' (Gruppe ohne Abschluss)';
            }

            if ($last->countsTowardsQuantity()) {
                if ($last->getSubtotalIndex() !== $index) {
                    // Eine Zeile ohne Werte unter neuem Index hat nichts zusammenzufassen.
                    $subtotal = $storesOnly ? null : 0.0;
                    $index = $last->getSubtotalIndex();
                }
                $subtotal = $subtotal === null || $value === null ? null : $subtotal + $value;
                $itemTotal = $itemTotal === null || $value === null ? null : $itemTotal + $value;
                $sum += $value ?? 0.0;
                $counted += $value === null || $storesOnly ? 0 : 1;
            }

            $stored = match (true) {
                $last->isSubtotal() => $subtotal,
                $last->isItemTotal() => $itemTotal,
                default => $value,
            };
            // Auch Hilfswerte werden abgelegt: sie zählen nicht zur Menge, aber
            // andere Zeilen greifen sie über ihre Adresse wieder auf.
            if ($last->getAddress() !== null) {
                $address = $this->address($last->getAddress()) ?? $last->getAddress();
                unset($results[$address]);
                if ($stored !== null) {
                    $results[$address] = $stored;
                }
            }

            if ($last->isSubtotal() || $last->isItemTotal()) {
                $subtotal = 0.0;
            }
            if ($last->isItemTotal()) {
                $itemTotal = 0.0;
            }
        }

        return ['quantity' => round($sum, 4), 'lines' => $counted, 'skipped' => $skipped];
    }

    /**
     * Splits a survey into its calculations: mostly one line each, but some
     * formulas run across records until a line closes them with `=` - evaluating
     * each record on its own would be nonsense. Every line of a calculation names
     * its formula (REB-VB 23.003, 2.1.2), so another one ends it as well.
     *
     * @return list<non-empty-list<GaebTakeoffLine>>
     */
    private function calculations(GaebItem $item): array {
        $calculations = [];
        $open = [];

        foreach ($item->getTakeoffLines() as $line) {
            $text = $line->isComment() || ($line->getFormula() === null && !$this->hasValues($line) && !$this->storesOnly($line));
            // Texte dürfen in einem Rechenansatz nicht stehen (2.2.9). Den Mittelwert, der auch
            // ohne `=` gilt, beendet ein Text deshalb; in den übrigen wird er überlesen.
            if ($open !== [] && ($text ? $this->isMean($open[0]) : !$this->continues($open, $line))) {
                $calculations[] = $open;
                $open = [];
            }
            if ($text) {
                continue;
            }
            // Auch Werte ohne Formelnummer gehen mit: sie werden gemeldet, nicht fallen gelassen.
            if (!in_array($line->getFormula(), self::MULTI_LINE, true)) {
                $calculations[] = [$line];

                continue;
            }

            $open[] = $line;
            if ($this->closesGroup($line)) {
                $calculations[] = $open;
                $open = [];
            }
        }

        // Eine offene Gruppe geht mit: sie wird gemeldet, nicht stillschweigend fallen gelassen.
        return $open === [] ? $calculations : [...$calculations, $open];
    }

    /**
     * Is the calculation closed? Without the `=` only a mean of one line is, and a
     * calculation of a single value (REB-VB 23.003, 2.1.3).
     *
     * @param non-empty-list<GaebTakeoffLine> $lines
     */
    private function isComplete(array $lines): bool {
        $last = $lines[count($lines) - 1];

        return !in_array($last->getFormula(), self::MULTI_LINE, true)
            || $this->closesGroup($last)
            || (count($lines) === 1 && $this->isMean($last))
            || $this->isSingleValue($lines);
    }

    /**
     * Does the line go on with the open calculation? It names the same formula - and
     * a single value stands on its own unless an operator ties the next one to it.
     *
     * @param non-empty-list<GaebTakeoffLine> $open
     */
    private function continues(array $open, GaebTakeoffLine $line): bool {
        return $line->getFormula() === $open[0]->getFormula()
            && (!$this->isSingleValue($open) || preg_match('/^\s*([-+*\/]|$)/', $line->getValues()[0] ?? '') === 1);
    }

    /** @param non-empty-list<GaebTakeoffLine> $lines */
    private function isSingleValue(array $lines): bool {
        return count($lines) === 1 && count($lines[0]->getValues()) === 1 && in_array($lines[0]->getFormula(), self::WITH_OPERATORS, true);
    }

    /** A line that has no values of its own and only stores the sum it closes (REB-VB 23.003, 2.2.7). */
    private function storesOnly(GaebTakeoffLine $line): bool {
        return $line->getFormula() === null && !$this->hasValues($line) && ($line->isSubtotal() || $line->isItemTotal());
    }

    /** Text that runs into the value fields is no value; a number or an address has a digit. */
    private function hasValues(GaebTakeoffLine $line): bool {
        return preg_match('/\d/', implode(' ', $line->getValues())) === 1;
    }

    private function isMean(GaebTakeoffLine $line): bool {
        return in_array($line->getFormula(), self::MEANS, true);
    }

    /**
     * Result of a single line including its factor; null when the formula is
     * unsupported or a field cannot be read.
     *
     * @param array<string, float> $results results of other addressed lines
     */
    public function line(GaebTakeoffLine $line, array $results = []): ?float {
        $formula = $line->getFormula();
        if ($formula === null || !isset(self::SUPPORTED[$formula])) {
            return null;
        }

        // Koordinaten und Querprofile rechnet nur total(): erst das `=` zeigt, dass alle Zeilen da sind.
        return in_array($formula, ['21', '22', '23', '25'], true) ? null : $this->evaluate([$line], $results);
    }

    /**
     * Does this line close its group? Beside the flag the parser sets from the
     * record, the free formula carries its `=` inside the expression - which
     * the REB demands, so it is enough on its own.
     */
    private function closesGroup(GaebTakeoffLine $line): bool {
        if ($line->closesResult()) {
            return true;
        }

        return $line->getFormula() === '91'
            && str_ends_with(rtrim($line->getValues()[0] ?? ''), '=');
    }

    /**
     * Result of the lines that make up one calculation, times the factor of the
     * first one, which holds for all of them (REB-VB 23.003, 2.2.8).
     *
     * @param non-empty-list<GaebTakeoffLine> $lines
     * @param array<string, float>            $results
     */
    private function evaluate(array $lines, array $results): ?float {
        $formula = (string) $lines[0]->getFormula();
        if ($this->defect($lines) !== null) {
            return null;
        }

        return $this->withFactor(match ($formula) {
            '00' => $this->calculation($lines, $results),
            '30' => $this->root($this->calculation($lines, $results)),
            // Die freie Formel setzt ihren Ausdruck aus den Zeilen zusammen; für
            // sich genommen ist keine Teilzeile ein gültiger Ausdruck.
            '91' => $this->freeFormula($this->expression($lines), $results),
            '23', '25' => $this->stationProfile($lines, $results, $formula),
            '21', '22' => $this->coordinates($lines, $results),
            default => $this->figure($formula, $this->values($lines, $results)),
        }, $lines[0]);
    }

    /**
     * Cross sections (23) and stationed trapezoidal profiles (25). Both walk a
     * chain of stations and apply the trapezoidal rule between neighbours:
     * `R = |St_i - St_i-1| * (F_i + F_i-1) / 2`, summed over all intervals.
     *
     * They differ only in how the area of one station is obtained. Formula 23
     * takes it ready-made - up to four part areas per station, usually computed
     * by formula 21/22 before and referred to by their address. Formula 25
     * derives it from the trapezium itself: `F = (a + b) / 2 * h`.
     *
     * Whether the result is a volume or a surface follows from what was fed in
     * (areas or lengths); the arithmetic is the same, which is why the REB puts
     * both under one formula number.
     *
     * @param  list<GaebTakeoffLine> $group
     * @param  array<string, float>  $results
     */
    private function stationProfile(array $group, array $results, string $formula): ?float {
        /** @var list<array{float, float}> $stations station and its area */
        $stations = [];

        foreach ($group as $line) {
            $v = $this->values([$line], $results);
            if ($v === null) {
                return null;
            }
            if ($v === []) {
                continue;
            }

            $area = $formula === '25'
                // hi, ai, bi - the trapezium of this station
                ? (isset($v[3]) ? ($v[2] + $v[3]) / 2 * $v[1] : null)
                // up to four part areas, already computed
                : array_sum(array_slice($v, 1));

            if ($area === null) {
                return null;
            }
            $stations[] = [$v[0], $area];
        }

        if (count($stations) < 2) {
            return null;
        }

        $total = 0.0;
        for ($i = 1; $i < count($stations); $i++) {
            $length = abs($stations[$i][0] - $stations[$i - 1][0]);
            $total += $length * ($stations[$i][1] + $stations[$i - 1][1]) / 2;
        }

        return $total;
    }

    /**
     * Polygon length (21) or the area of an irregular polygon after Gauss (22).
     * Both take an unlimited list of y/z pairs; an odd trailing value is the
     * thickness `D`, which turns the length into an area and the area into a
     * volume.
     *
     * @param  list<GaebTakeoffLine>  $group
     * @param  array<string, float>   $results
     */
    private function coordinates(array $group, array $results): ?float {
        $formula = $group[0]->getFormula();
        $values = $this->values($group, $results);
        if ($values === null) {
            return null;
        }

        $thickness = null;
        if (count($values) % 2 === 1) {
            $thickness = array_pop($values);
        }
        if (count($values) < 4) {
            return null;
        }

        $points = array_chunk($values, 2);
        $result = $formula === '21' ? $this->polygonLength($points) : $this->gaussArea($points);

        return $result * ($thickness ?? 1.0);
    }

    /** @param list<list<float>> $points */
    private function polygonLength(array $points): float {
        $length = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $length += sqrt(($points[$i][0] - $points[$i - 1][0]) ** 2 + ($points[$i][1] - $points[$i - 1][1]) ** 2);
        }

        return $length;
    }

    /**
     * Gauss's area formula. The polygon closes on itself, so the last point is
     * followed by the first again.
     *
     * @param list<list<float>> $points
     */
    private function gaussArea(array $points): float {
        $sum = 0.0;
        $count = count($points);
        for ($i = 0; $i < $count; $i++) {
            $next = $points[($i + 1) % $count];
            $sum += ($points[$i][0] - $next[0]) * ($points[$i][1] + $next[1]);
        }

        return abs($sum) / 2;
    }

    /** Is the formula of this line one the calculator can evaluate? */
    public function supports(GaebTakeoffLine $line): bool {
        $formula = $line->getFormula();

        return $formula !== null && isset(self::SUPPORTED[$formula]);
    }

    /** @param list<float>|null $v scaled values, null when one of them cannot be read */
    private function figure(string $formula, ?array $v): ?float {
        return $v === null ? null : match ($formula) {
            // Every area formula becomes a volume once a height follows it -
            // the prism over the same base. The extra value is always the last.
            '01' => isset($v[1]) ? $this->withHeight($v[0] * $v[1] / 2, $v, 2) : null,
            '02' => isset($v[2]) ? $this->withHeight($v[0] * $v[1] * sin($this->gonToRadians($v[2])) / 2, $v, 3) : null,
            '03' => isset($v[2]) ? $this->withHeight($this->heron($v[0], $v[1], $v[2]), $v, 3) : null,
            '04' => isset($v[1]) ? $this->withHeight($v[0] * $v[1], $v, 2) : null,
            '05' => isset($v[2]) ? $this->withHeight(($v[0] + $v[1]) / 2 * $v[2], $v, 3) : null,
            // Circle sector; a full circle is 400 gon.
            '07' => isset($v[1]) ? $this->withHeight($v[0] ** 2 * M_PI * $v[1] / 400, $v, 2) : null,
            '08' => isset($v[2]) ? $this->withHeight(($v[0] ** 2 - $v[1] ** 2) * M_PI * $v[2] / 400, $v, 3) : null,
            // Parabolic segment: two thirds of the enclosing rectangle.
            '09' => isset($v[1]) ? $this->withHeight(2 * $v[0] * $v[1] / 3, $v, 2) : null,
            // Fläche zwischen Bogen und Tangenten: beide Dreiecke ohne den Kreissektor.
            // Ab 200 gon (gestreckter Winkel) schneiden sich die Tangenten nicht mehr.
            '10' => isset($v[1]) && $v[1] < 200
                ? $this->withHeight($v[0] ** 2 * (tan($this->gonToRadians($v[1] / 2)) - $this->gonToRadians($v[1] / 2)), $v, 2)
                : null,
            // Lateral surface of a truncated cone sector (a cone has r = 0).
            '11' => isset($v[3])
                ? ($v[0] + $v[1]) * sqrt(($v[0] - $v[1]) ** 2 + $v[3] ** 2) * M_PI * $v[2] / 400
                : null,
            '12' => isset($v[3])
                ? ($v[0] ** 2 + $v[0] * $v[1] + $v[1] ** 2) * $v[3] * M_PI * $v[2] / (3 * 400)
                : null,
            // Prisma über einem Dreieck, dessen drei Kanten unterschiedlich
            // hoch sind: die mittlere Höhe ist ein Drittel ihrer Summe.
            '13' => isset($v[4]) ? $v[0] * $v[1] * ($v[2] + $v[3] + $v[4]) / 6 : null,
            // Pyramidenstümpfe: A/B ist die Grundfläche, a/b die Deckfläche.
            // Für eine volle Pyramide werden a und b als 0 eingetragen.
            '14' => isset($v[4]) ? $this->frustum($v) / 12 : null,
            '15' => isset($v[4]) ? $this->frustum($v) / 6 : null,
            // Das Rechenzeichen entscheidet: a + b gibt die Hypotenuse, c - a die andere Kathete.
            '20' => isset($v[1]) ? sqrt($v[0] ** 2 + ($v[1] < 0 ? -1 : 1) * $v[1] ** 2) : null,
            '31' => $v === [] ? null : array_sum($v) / count($v),
            '32' => $v === [] ? null : sqrt(array_sum(array_map(static fn (float $x): float => $x ** 2, $v)) / count($v)),
            default => null,
        };
    }

    /**
     * Result of values with operators between them, across all lines of the
     * calculation. Multiplication and division go before addition and subtraction
     * (REB-VB 23.003, 2.1.3); a value without an operator is added.
     *
     * @param list<GaebTakeoffLine> $group
     * @param array<string, float>  $results
     */
    private function calculation(array $group, array $results): ?float {
        $sum = null;
        $term = 0.0;

        foreach ($this->read($group, $results) as [$field, $value]) {
            if ($value === null || ($value === 0.0 && str_starts_with($field, '/'))) {
                return null;
            }
            if (str_starts_with($field, '*')) {
                $term *= $value;
            } elseif (str_starts_with($field, '/')) {
                $term /= $value;
            } else {
                $sum = ($sum ?? 0.0) + $term;
                $term = $value;
            }
        }

        return $sum === null ? null : $sum + $term;
    }

    private function root(?float $value): ?float {
        return $value === null || $value < 0 ? null : sqrt($value);
    }

    /**
     * Multiplies an area by the height that follows it, if one was given. The
     * REB catalogue writes each area formula twice: once as a face, once as the
     * prism over it - distinguished solely by the extra value.
     *
     * @param list<float> $v
     */
    private function withHeight(?float $area, array $v, int $heightIndex): ?float {
        if ($area === null) {
            return null;
        }

        return isset($v[$heightIndex]) ? $area * $v[$heightIndex] : $area;
    }

    /**
     * Shared body of the two frustum formulas: base A/B, top a/b and height H.
     * Only the divisor differs - twelve for the triangular, six for the
     * rectangular one.
     *
     * @param list<float> $v A, B, H, a, b
     */
    private function frustum(array $v): float {
        return (2 * $v[0] * $v[1] + 2 * $v[3] * $v[4] + $v[0] * $v[4] + $v[3] * $v[1]) * $v[2];
    }

    private function heron(float $a, float $b, float $c): ?float {
        $s = ($a + $b + $c) / 2;
        $area = $s * ($s - $a) * ($s - $b) * ($s - $c);

        return $area <= 0 ? null : sqrt($area);
    }

    /**
     * Free formula: an expression with the comma as decimal separator. It is
     * evaluated by a parser of its own - never by `eval`, because the text
     * comes from a foreign file.
     *
     * @param array<string, float> $results
     */
    private function freeFormula(string $expression, array $results): ?float {
        if ($expression === '') {
            return null;
        }

        // Ein reiner Adressverweis übernimmt die Zwischensumme jener Zeile.
        $address = $this->address($expression);
        if ($address !== null) {
            return $results[$address] ?? null;
        }

        try {
            return (new GaebExpression)->evaluate($expression);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Expression of the free formula, put together from its lines, without the closing `=`.
     *
     * @param list<GaebTakeoffLine> $group
     */
    private function expression(array $group): string {
        $expression = '';
        foreach ($group as $line) {
            $expression .= $line->getValues()[0] ?? '';
        }

        return rtrim(ltrim($expression), '= ');
    }

    /** Result times the factor of its line; null when either has no finite value. */
    private function withFactor(?float $result, GaebTakeoffLine $line): ?float {
        $factor = $this->factor($line);
        if ($result === null || $factor === null || !is_finite($result * $factor)) {
            return null;
        }

        return $result * $factor;
    }

    /**
     * Factor of a line; null when it cannot be read. An empty field means one, a
     * minus alone takes the line off once (REB-VB 23.003, 2.2.8).
     */
    private function factor(GaebTakeoffLine $line): ?float {
        $factor = str_replace(' ', '', (string) $line->getFactor());

        return match ($factor) {
            '' => 1.0,
            '-' => -1.0,
            default => $this->number($factor),
        };
    }

    /**
     * Values of a group, or null when one of them cannot be read.
     *
     * @param  list<GaebTakeoffLine> $group
     * @param  array<string, float>  $results
     * @return list<float>|null
     */
    private function values(array $group, array $results): ?array {
        $values = [];
        foreach ($this->read($group, $results) as [, $value]) {
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        return $values;
    }

    /**
     * Value fields of a group, each with its value - null where it has none.
     *
     * Where a formula has operators between its values, they stay in front of the
     * field. The one before the first value on a continuation line still sits behind
     * the last field of the line before, where the parser keeps it as an entry of
     * its own.
     *
     * @param  list<GaebTakeoffLine> $group
     * @param  array<string, float>  $results
     * @return list<array{string, ?float}>
     */
    private function read(array $group, array $results): array {
        $formula = $group[0]->getFormula();
        $calculation = in_array($formula, self::WITH_OPERATORS, true);
        $read = [];
        $operator = '';

        foreach ($group as $line) {
            foreach ($line->getValues() as $index => $field) {
                $field = trim(str_replace('=', '', $field));
                // In der Polygonlänge trennt ein abgesetztes Minus zwei Teillängen; es ist kein Vorzeichen.
                if ($formula !== '21') {
                    $field = str_replace(' ', '', $field);
                }
                if ($calculation) {
                    if ($field === '') {
                        continue;
                    }
                    if ($operator === '' && in_array($field, ['+', '-', '*', '/'], true)) {
                        $operator = $field;

                        continue;
                    }
                    // Ein eigenes Vorzeichen verträgt sich nur mit dem Plus davor.
                    $field = $operator === '+' && preg_match('/^[+-]|[+-]$/', $field) === 1 ? $field : $operator . $field;
                    $operator = '';
                }
                // Mal und Geteilt binden an den Wert davor; der erste hat keinen.
                $number = $calculation && $read !== [] ? substr($field, strspn($field, '*/', 0, 1)) : $field;
                // Nur die Station (erster Wert der Querprofile) darf einen Dezimaltrenner tragen.
                $station = $index === 0 && ($formula === '23' || $formula === '25');
                $read[] = [$field, $this->value($number, $results, $station)];
            }
        }
        // Ein Rechenzeichen, dem kein Wert folgt: der Wert fehlt, er ist nicht null.
        if ($operator !== '') {
            $read[] = [$operator, null];
        }

        return $read;
    }

    /**
     * Value field: a number - or the address of another line, whose result is
     * taken instead. A survey refers to what it computes elsewhere rather than
     * repeating it.
     *
     * @param array<string, float> $results
     */
    private function value(string $field, array $results, bool $decimal): ?float {
        $name = trim($field, '+-');
        $address = $this->address($name);
        if ($address === null) {
            return $this->number($field, $decimal);
        }
        $result = strlen($field) > strlen($name) + 1 ? null : $results[$address] ?? null;

        return $result === null ? null : (str_contains($field, '-') ? -$result : $result);
    }

    /**
     * Integer with three implied decimals and at most one sign, in front of it or
     * - as some writers have it - behind it.
     */
    private function number(string $field, bool $decimal = false): ?float {
        $digits = trim($field, '+-');
        if (strlen($field) > strlen($digits) + 1) {
            return null;
        }
        if ($decimal && preg_match('/^\d+[.,]\d+$/', $digits) === 1) {
            $value = (float) str_replace(',', '.', $digits);
        } elseif (ctype_digit($digits)) {
            $value = (float) $digits / self::VALUE_SCALE;
        } else {
            return null;
        }

        return str_contains($field, '-') ? -$value : $value;
    }

    /**
     * Address of a line: a sheet number of up to four digits, a letter for the
     * line and one more digit. Blanks and zeros in front of the sheet number mean
     * the same, so it is filled up here; null when the text is no address.
     */
    private function address(string $value): ?string {
        return preg_match('/^\d{1,4}[A-Za-z]\d$/', $value) === 1 ? str_pad($value, 6, '0', STR_PAD_LEFT) : null;
    }

    /** REB angles are given in gon: 400 gon are a full circle. */
    private function gonToRadians(float $gon): float {
        return $gon * M_PI / 200;
    }

    /**
     * What is wrong with the layout of a calculation although every field can be
     * read; null when nothing is. Ignored, each of these would alter the result.
     *
     * @param non-empty-list<GaebTakeoffLine> $lines
     */
    private function defect(array $lines): ?string {
        $first = $lines[0];
        $last = $lines[count($lines) - 1];

        foreach ($lines as $line) {
            $count = count($line->getValues());
            $most = GaebTakeoffRecord::MAX_VALUES[(string) $line->getFormula()] ?? $count;
            if ($count > $most) {
                return "{$count} Werte, die Formel nimmt höchstens {$most}";
            }
            // Übersprungen läge die Fläche der Station zwischen denen der Nachbarn.
            if ($count === 1 && in_array($line->getFormula(), ['23', '25'], true)) {
                return "die Station „{$line->getValues()[0]}“ hat keine Fläche";
            }
            // Die Dicke gibt es nur in der letzten Zeile; davor stehen ganze Koordinatenpaare.
            if ($line !== $last && $count % 2 === 1 && in_array($line->getFormula(), ['21', '22'], true)) {
                return 'in einer Zeile fehlt zu einer Koordinate die zweite';
            }
            // Der Faktor steht in der ersten Zeile (2.2.8), das Kennzeichen in der letzten (2.2.4).
            if (!in_array((string) $line->getFactor(), ['', (string) $first->getFactor()], true)) {
                return "der Faktor „{$line->getFactor()}“ steht nicht in der ersten Zeile";
            }
            if ($line->getKind() !== $last->getKind() && ($line->isHelper() || $line->isSubtotal() || $line->isItemTotal())) {
                return "das Kennzeichen „{$line->getKind()}“ steht nicht in der letzten Zeile";
            }
        }

        return null;
    }

    /**
     * Why a line has no result: the first field that cannot be read. Null when
     * all of them can - then it is the formula itself.
     *
     * @param non-empty-list<GaebTakeoffLine> $group
     * @param array<string, float>            $results
     */
    private function obstacle(array $group, array $results): ?string {
        $defect = $this->defect($group);
        if ($defect !== null) {
            return $defect;
        }
        if ($this->factor($group[0]) === null) {
            return "der Faktor „{$group[0]->getFactor()}“ ist nicht lesbar";
        }
        if ($group[0]->getFormula() === '91') {
            $expression = $this->expression($group);
            if ($this->address($expression) !== null) {
                return "die Adresse {$expression} hat kein Ergebnis";
            }
            try {
                (new GaebExpression)->evaluate($expression);
            } catch (InvalidArgumentException $e) {
                return rtrim($e->getMessage(), '.');
            }

            return null;
        }

        foreach ($this->supports($group[0]) ? $this->read($group, $results) : [] as [$field, $value]) {
            if ($value === null) {
                $name = trim($field, '+-*/');

                return match (true) {
                    $field === '' => 'ein Wertfeld ist leer',
                    $this->address($name) !== null => "die Adresse {$name} hat kein Ergebnis",
                    default => "der Wert „{$field}“ ist nicht lesbar",
                };
            }
            if ($value === 0.0 && str_starts_with($field, '/')) {
                return 'Division durch null';
            }
        }

        return null;
    }

    private function reason(GaebTakeoffLine $line, ?string $obstacle = null): string {
        $formula = $line->getFormula();

        return ($formula === null ? 'Werte ohne Formelnummer werden nicht berechnet' : "Formel {$formula} wird nicht berechnet")
            . ($line->getAddress() !== null ? " (Zeile {$line->getAddress()})" : '')
            . ($obstacle !== null ? ": {$obstacle}" : '') . '.';
    }
}

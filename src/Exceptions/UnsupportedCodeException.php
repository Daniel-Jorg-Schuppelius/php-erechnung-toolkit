<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : UnsupportedCodeException.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Exceptions;

use RuntimeException;

/**
 * Ein Code, den das Toolkit nicht abbilden kann und für den kein Ersatz taugt.
 *
 * Betrifft die Belegwährung: jeder Betrag des Belegs hinge an der geratenen
 * Währung, ein Hinweis allein ließe sich übersehen.
 */
final class UnsupportedCodeException extends RuntimeException {
    /** Der Code steht nur in der Meldung, wenn er wie einer aussieht; sonst wäre es Beleginhalt. */
    public static function currency(string $code, string $field): self {
        return new self(preg_match('/^[A-Z]{3}$/D', $code) === 1
            ? sprintf('Unsupported currency code %s in %s.', $code, $field)
            : sprintf('No valid currency code in %s.', $field));
    }
}

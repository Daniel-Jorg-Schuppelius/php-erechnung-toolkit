<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb2000Object.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Entities\Gaeb\GaebSubDescription;

/**
 * An object of a GAEB 2000 file while it is being read: everything between
 * `#begin[Name]` and `#end[Name]`.
 *
 * @internal Working state of {@see \ERechnungToolkit\Parsers\Gaeb2000Parser}
 */
final class Gaeb2000Object {
    /** @var array<string, string> */
    public array $fields = [];

    /** @var list<GaebSubDescription> */
    public array $subDescriptions = [];

    /** Place of a group in the list of groups, null until it is entered there. */
    public ?int $section = null;

    /** A group without an ordinal number: its content belongs to the group above. */
    public bool $isSkipped = false;

    /**
     * @param int     $line  where the object begins, for messages
     * @param ?string $group ordinal number of the group it stands in
     */
    public function __construct(
        public readonly string $name,
        public readonly int $line,
        public ?string $group
    ) {}

    /** A field with content; an empty one counts as not given. */
    public function get(string $tag): ?string {
        $value = $this->fields[$tag] ?? '';

        return $value === '' ? null : $value;
    }
}

<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TakeoffRecordException.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Exceptions;

use InvalidArgumentException;

/**
 * Eine Aufmaßzeile, die der Satz der REB-VB 23.003 nicht unverfälscht aufnimmt.
 *
 * Gekürzt ergäbe sie beim Empfänger still eine andere Menge. Die Meldung nennt
 * Position, Zeile und Feld. Erbt von InvalidArgumentException, damit bestehende
 * catch-Blöcke greifen.
 */
final class TakeoffRecordException extends InvalidArgumentException {
    /**
     * @param string      $field  Feld des Satzes, z. B. „Wert“ oder „Faktor“
     * @param string      $reason was nicht passt
     * @param string|null $item   Ordnungszahl der Position
     * @param string|null $row    Adresse der Zeile, ohne Adresse ihre Nummer in der Position
     */
    public function __construct(
        private readonly string $field,
        private readonly string $reason,
        private readonly ?string $item = null,
        private readonly ?string $row = null,
    ) {
        $place = implode(', ', array_filter([
            $item === null ? null : "Position {$item}",
            $row === null ? null : "Zeile {$row}",
        ]));

        parent::__construct('Aufmaßzeile nicht darstellbar' . ($place === '' ? '' : " ({$place})") . ": {$field} {$reason}.");
    }

    /** Dieselbe Absage mit der Stelle im Dokument; der Satz selbst kennt sie nicht. */
    public function at(string $item, string $row): self {
        return new self($this->field, $this->reason, $item, $row);
    }

    public function getField(): string {
        return $this->field;
    }

    public function getItem(): ?string {
        return $this->item;
    }

    /** Adresse der Zeile, ohne Adresse ihre Nummer in der Position. */
    public function getRow(): ?string {
        return $this->row;
    }
}

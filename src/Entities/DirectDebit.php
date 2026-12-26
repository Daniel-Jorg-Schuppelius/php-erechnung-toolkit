<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DirectDebit.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Entities;

/**
 * Direct debit (BG-19): the payee collects the amount from the buyer's account.
 */
final class DirectDebit {
    public function __construct(
        private readonly ?string $mandateReference = null,
        private readonly ?string $creditorId = null,
        private readonly ?string $debitedIban = null,
    ) {}

    /** Mandate reference (BT-89). */
    public function getMandateReference(): ?string {
        return $this->mandateReference;
    }

    /** Creditor identifier (BT-90) of the payee or, without a payee, of the seller. */
    public function getCreditorId(): ?string {
        return $this->creditorId;
    }

    /** Debited account identifier (BT-91). */
    public function getDebitedIban(): ?string {
        return $this->debitedIban;
    }
}

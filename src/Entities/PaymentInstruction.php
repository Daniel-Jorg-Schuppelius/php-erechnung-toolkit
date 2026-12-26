<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PaymentInstruction.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Entities;

use ERechnungToolkit\Enums\PaymentMeansCode;

/**
 * One payment instruction (BG-16) with its credit transfer account (BG-17).
 *
 * An invoice may offer several accounts; IBAN and BIC of one instruction belong
 * together. The account of the first one is also the bank account of the payee
 * or, without a payee, of the seller.
 */
final class PaymentInstruction {
    public function __construct(
        private readonly string $typeCode,
        private readonly ?string $iban = null,
        private readonly ?string $bic = null,
        private readonly ?string $accountName = null,
    ) {}

    /** Code (BT-81, UNTDID 4461) as read or given, also one {@see PaymentMeansCode} does not know. */
    public function getTypeCode(): string {
        return $this->typeCode;
    }

    public function getPaymentMeansCode(): ?PaymentMeansCode {
        return PaymentMeansCode::tryFrom($this->typeCode);
    }

    /** Payment account identifier (BT-84) as read, without the blanks {@see Party::getIban()} adds. */
    public function getIban(): ?string {
        return $this->iban;
    }

    /** Payment service provider identifier (BT-86). */
    public function getBic(): ?string {
        return $this->bic;
    }

    /** Payment account name (BT-85). */
    public function getAccountName(): ?string {
        return $this->accountName;
    }
}

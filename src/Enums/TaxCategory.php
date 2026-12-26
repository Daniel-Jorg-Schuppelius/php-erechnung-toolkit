<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TaxCategory.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Enums;

use InvalidArgumentException;

/**
 * VAT Category Code according to UNCL5305 (EN 16931).
 *
 * Defines the VAT category for invoice lines and totals.
 *
 * @see https://docs.peppol.eu/poacc/billing/3.0/codelist/UNCL5305/
 */
enum TaxCategory: string {
    /** Standard rate (Regelsteuersatz) */
    case STANDARD = 'S';

    /** Zero rated goods (Nullsteuersatz) */
    case ZERO_RATED = 'Z';

    /** Exempt from tax (Steuerbefreit) */
    case EXEMPT = 'E';

    /** Reverse charge (Steuerschuldumkehr) */
    case REVERSE_CHARGE = 'AE';

    /** Intra-Community supply (Innergemeinschaftliche Lieferung) */
    case INTRA_COMMUNITY = 'K';

    /** Export outside the EU (Ausfuhrlieferung) */
    case EXPORT = 'G';

    /** Outside scope of tax (Nicht steuerbar) */
    case OUT_OF_SCOPE = 'O';

    /** Canary Islands general indirect tax (IGIC) */
    case IGIC = 'L';

    /** Tax for production, services and importation (IPSI) */
    case IPSI = 'M';

    /** Split payment, Italy: the buyer pays the VAT to the state (Scissione dei pagamenti) */
    case SPLIT_PAYMENT = 'B';

    /**
     * Returns the German label.
     */
    public function label(): string {
        return match ($this) {
            self::STANDARD => 'Regelsteuersatz',
            self::ZERO_RATED => 'Nullsteuersatz',
            self::EXEMPT => 'Steuerbefreit',
            self::REVERSE_CHARGE => 'Steuerschuldumkehr (Reverse Charge)',
            self::INTRA_COMMUNITY => 'Innergemeinschaftliche Lieferung',
            self::EXPORT => 'Ausfuhrlieferung',
            self::OUT_OF_SCOPE => 'Nicht steuerbar',
            self::IGIC => 'IGIC (Kanarische Inseln)',
            self::IPSI => 'IPSI',
            self::SPLIT_PAYMENT => 'Split Payment (Italien)',
        };
    }

    /**
     * Returns the default German VAT rate for this category.
     */
    public function defaultRate(): float {
        return match ($this) {
            self::STANDARD => 19.0,
            self::ZERO_RATED, self::EXEMPT, self::REVERSE_CHARGE,
            self::INTRA_COMMUNITY, self::EXPORT, self::OUT_OF_SCOPE => 0.0,
            self::IGIC => 7.0,
            self::IPSI => 10.0,
            self::SPLIT_PAYMENT => 22.0,
        };
    }

    /**
     * Checks if tax amount should be calculated.
     */
    public function isTaxable(): bool {
        return match ($this) {
            self::STANDARD, self::IGIC, self::IPSI, self::SPLIT_PAYMENT => true,
            default => false,
        };
    }

    /**
     * Whether lines, allowances and charges of this category carry a VAT rate
     * (BT-152, BT-96, BT-103). "Not subject to VAT" carries none (BR-O-05 to
     * BR-O-07); its VAT breakdown keeps the rate 0, which XRechnung requires (BR-DE-14).
     */
    public function hasRate(): bool {
        return $this !== self::OUT_OF_SCOPE;
    }

    /**
     * Whether a VAT breakdown of this category needs an exemption reason
     * (BT-120 or BT-121): BR-E-10, BR-AE-10, BR-IC-10, BR-G-10, BR-O-10.
     * All other categories must not carry one (BR-S-10, BR-Z-10, BR-AF-10, BR-AG-10).
     */
    public function requiresExemptionReason(): bool {
        return match ($this) {
            self::EXEMPT, self::REVERSE_CHARGE, self::INTRA_COMMUNITY, self::EXPORT, self::OUT_OF_SCOPE => true,
            default => false,
        };
    }

    /** Code einer Kategorie, auch wenn sie keinen eigenen Fall hat; leer gilt als nicht angegeben. */
    public static function codeOf(self|string|null $category): ?string {
        $code = $category instanceof self ? $category->value : trim((string) $category);

        return $code !== '' ? $code : null;
    }

    /** Wie {@see hasRate()} für einen Code; ein unbekannter behält seinen Satz. */
    public static function codeHasRate(string $code): bool {
        return self::tryFrom($code)?->hasRate() ?? true;
    }

    /**
     * Steuersatz einer neuen Position oder eines neuen Nachlasses: ohne Angabe
     * der übliche der Kategorie. Z, E, AE, K und G verlangen 0 (BR-Z-05, BR-E-05,
     * BR-AE-05, BR-IC-05, BR-G-05) - ein anderer Satz wiese Steuer aus, die
     * niemand schuldet. Bei O zählt der Satz nicht, er wird nie ausgegeben.
     *
     * @throws InvalidArgumentException wenn die Kategorie den Satz nicht zulässt
     */
    public function rateFor(?float $percent): float {
        if ($percent === null) {
            return $this->defaultRate();
        }
        if ($this->hasRate() && !$this->isTaxable() && $percent !== 0.0) {
            throw new InvalidArgumentException("Steuerkategorie {$this->value} verlangt den Satz 0, angegeben sind {$percent} %.");
        }

        return $percent;
    }

    /**
     * Creates from UNCL5305 code string.
     */
    public static function fromCode(string $code): ?self {
        return self::tryFrom($code);
    }
}

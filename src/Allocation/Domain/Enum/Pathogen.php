<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Pathogen named in the IVENA free text (ADR 054, positive list). The order of the cases is the order in which an
 * allocation's pathogens are stored.
 */
enum Pathogen: string
{
    case COVID = 'covid';
    case INFLUENZA = 'influenza';
    case RSV = 'rsv';
    case MRSA = 'mrsa';
    case MRGN3 = 'mrgn3';
    case MRGN4 = 'mrgn4';
    /** Multi-resistant gram-negative bacteria without a class. */
    case MRGN = 'mrgn';
    case VRE = 'vre';
    case ESBL = 'esbl';
    /** Clostridioides difficile. */
    case CDIFF = 'cdiff';
    case NORO = 'noro';
    case TBC = 'tbc';
    case PSEUDOMONAS = 'pseudomonas';
    case SCABIES = 'scabies';
    /** Varicella zoster virus: chickenpox and shingles. */
    case VZV = 'vzv';
    /** Group A streptococci, including scarlet fever. */
    case STREP_A = 'strep_a';
    case LICE = 'lice';
    case MEASLES = 'measles';
    case MENINGOCOCCI = 'meningococci';
    case PERTUSSIS = 'pertussis';
    case MPOX = 'mpox';
    case SALMONELLA = 'salmonella';
    case ROTAVIRUS = 'rotavirus';
    case ADENOVIRUS = 'adenovirus';
    case LEGIONELLA = 'legionella';
    case EHEC = 'ehec';
}

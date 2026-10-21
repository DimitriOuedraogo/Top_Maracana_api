<?php

namespace Tests\Unit;

use App\Support\PrizeDescription;
use PHPUnit\Framework\TestCase;

class PrizeDescriptionTest extends TestCase
{
    public function test_parse_cas_nominal(): void
    {
        $parsed = PrizeDescription::parse('1er: 500 000 FCFA | 2e: 250 000 FCFA | 3e: 100 000 FCFA | Venez nombreux');

        $this->assertSame([
            ['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => null],
            ['type' => 'rank', 'rank' => 2, 'amount' => 250000, 'item' => null],
            ['type' => 'rank', 'rank' => 3, 'amount' => 100000, 'item' => null],
        ], $parsed['prizes']);
        $this->assertSame('Venez nombreux', $parsed['prize_notes']);
    }

    public function test_parse_texte_libre_seul(): void
    {
        $parsed = PrizeDescription::parse('Trophée + 500 000 FCFA');

        $this->assertSame([], $parsed['prizes']);
        $this->assertSame('Trophée + 500 000 FCFA', $parsed['prize_notes']);
    }

    public function test_parse_montant_avec_lot(): void
    {
        $this->assertSame(
            [['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée']],
            PrizeDescription::parse('1er: 500 000 FCFA + Trophée')['prizes']
        );
        $this->assertSame(
            [['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée + médailles']],
            PrizeDescription::parse('1er: Trophée + 500 000 FCFA + médailles')['prizes']
        );
    }

    public function test_parse_montant_non_extractible_va_dans_item(): void
    {
        $this->assertSame(
            [['type' => 'rank', 'rank' => 2, 'amount' => null, 'item' => 'Trophée 2026']],
            PrizeDescription::parse('2e: Trophée 2026')['prizes']
        );
    }

    public function test_parse_chaine_vide_ou_null(): void
    {
        $empty = ['prizes' => [], 'prize_notes' => null];

        $this->assertSame($empty, PrizeDescription::parse(null));
        $this->assertSame($empty, PrizeDescription::parse(''));
        $this->assertSame($empty, PrizeDescription::parse('   |  '));
    }

    public function test_parse_doublon_et_cle_inconnue_vont_dans_les_notes(): void
    {
        $parsed = PrizeDescription::parse('1er: 500000 | 1er: 300 000 | Note: venez nombreux');

        $this->assertCount(1, $parsed['prizes']);
        $this->assertSame('1er: 300 000 | Note: venez nombreux', $parsed['prize_notes']);
    }

    public function test_format_ancien_format(): void
    {
        $description = PrizeDescription::format([
            ['type' => 'top_scorer', 'amount' => 25000, 'item' => 'Ballon officiel'],
            ['type' => 'rank', 'rank' => 2, 'amount' => 250000, 'item' => null],
            ['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée'],
        ], 'Trophée : offert par la mairie | merci');

        $this->assertSame(
            '1er: 500 000 FCFA + Trophée | 2e: 250 000 FCFA | Meilleur buteur — 25 000 FCFA + Ballon officiel'
            . ' | Trophée - offert par la mairie / merci',
            $description
        );
    }

    public function test_format_sans_prix_ni_notes(): void
    {
        $this->assertNull(PrizeDescription::format([], null));
    }

    public function test_aller_retour_conserve_les_prix(): void
    {
        $prizes = [
            ['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée + médailles'],
            ['type' => 'rank', 'rank' => 3, 'amount' => null, 'item' => 'Ballon'],
            ['type' => 'best_goalkeeper', 'rank' => null, 'amount' => 10000, 'item' => null],
        ];

        $this->assertSame($prizes, PrizeDescription::parse(PrizeDescription::format($prizes, null))['prizes']);
    }
}

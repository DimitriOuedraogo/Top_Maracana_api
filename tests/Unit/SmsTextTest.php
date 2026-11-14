<?php

namespace Tests\Unit;

use App\Support\SmsText;
use PHPUnit\Framework\TestCase;

class SmsTextTest extends TestCase
{
    public function test_alphabet_gsm7_et_longueur(): void
    {
        $this->assertTrue(SmsText::isGsm7('Rappel : demain à 16h00, Étalons vs Aigles. Soyez là !'));
        $this->assertFalse(SmsText::isGsm7('Fête au stade'));      // ê hors GSM-7
        $this->assertFalse(SmsText::isGsm7('Garçon'));             // ç minuscule hors GSM-7
        $this->assertFalse(SmsText::isGsm7('Bravo ⚽'));

        $this->assertSame(160, SmsText::length(str_repeat('a', 160)));
        $this->assertSame(1, SmsText::segments(str_repeat('a', 160)));
        $this->assertSame(2, SmsText::segments(str_repeat('a', 161)));
        $this->assertSame(3, SmsText::segments(str_repeat('a', 307)));
        $this->assertSame(2, SmsText::length('€'));                // extension GSM-7 : compte double

        // Un seul caractère Unicode : limite à 70
        $this->assertSame(1, SmsText::segments('ê' . str_repeat('a', 69)));
        $this->assertSame(2, SmsText::segments('ê' . str_repeat('a', 70)));
    }

    public function test_conversion_en_gsm7(): void
    {
        // ê → e, apostrophe et tiret typographiques remplacés ; É fait partie de GSM-7 et reste
        $this->assertSame("Fete du Maracana a l'Étoile - c'est la fin...",SmsText::toGsm7('Fête du Maracana a l’Étoile – c’est la fin…'));
        $this->assertSame('Les Étalons à 16h', SmsText::toGsm7('Les Étalons à 16h')); // déjà en GSM-7 : inchangé
        $this->assertSame('Bravo ?', SmsText::toGsm7('Bravo ⚽'));
        $this->assertTrue(SmsText::isGsm7(SmsText::toGsm7('Garçon forêt Noël « œuvre »')));
    }

    public function test_noms_raccourcis(): void
    {
        $this->assertSame('Les Lions', SmsText::shorten('  Les Lions ', 20));
        $this->assertSame('Association Sporti.', SmsText::shorten('Association Sportive de Ouagadougou', 19));
        $this->assertSame(19, mb_strlen(SmsText::shorten('Association Sportive de Ouagadougou', 19)));
    }
}

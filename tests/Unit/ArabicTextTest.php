<?php

namespace Tests\Unit;

use App\Support\ArabicText;
use PHPUnit\Framework\TestCase;

/**
 * Arabic and Kurdish texts for the PDF engine: joined letters, in the order they are seen.
 */
class ArabicTextTest extends TestCase
{
    public function test_letters_are_joined_and_put_in_the_order_they_are_seen(): void
    {
        // Karwan: alef and reh never join the letter after them.
        $this->assertSame("\u{FEE5}\u{FE8D}\u{FEED}\u{FEAD}\u{FE8E}\u{FB90}", ArabicText::visual('کاروان'));
        // Lam and alef are one letter, and the words change places too.
        $this->assertSame("\u{FEDE}\u{FEE3}\u{FEF7}\u{FE8D} \u{FE94}\u{FEDB}\u{FEAE}\u{FEB7}", ArabicText::visual('شركة الأمل'));
    }

    public function test_kurdish_letters_without_a_joined_shape_keep_their_mark(): void
    {
        $this->assertSame("\u{FEE6}\u{FEE4}\u{FBFF}\u{030C}\u{FEEB}", ArabicText::visual('هێمن'));
        $this->assertSame("\u{06B5}\u{FE8E}\u{FEE3}", ArabicText::visual('ماڵ'));
    }

    public function test_numbers_and_other_scripts_keep_their_order(): void
    {
        $this->assertSame("Raz \u{FEAD}\u{FE8E}\u{FB90} Ltd", ArabicText::visual('Raz کار Ltd'));
        $this->assertSame("(12 \u{FEAD}\u{FE8E}\u{FB90}) 60.5 \u{FEAD}\u{FE8E}\u{FB90}", ArabicText::visual('کار 60.5 (کار 12)'));
        $this->assertSame('Müller & Söhne, 12 €', ArabicText::visual('Müller & Söhne, 12 €'));
    }

    public function test_only_the_texts_of_a_page_change(): void
    {
        $html = '<style>p::before { content: "کار" }</style><p title="کار">کار<br>کار &amp; Raz</p>';
        $seen = "\u{FEAD}\u{FE8E}\u{FB90}";

        $this->assertSame('<style>p::before { content: "کار" }</style><p title="کار">'.$seen.'<br>'.$seen.' &amp; Raz</p>', ArabicText::inHtml($html));
    }
}

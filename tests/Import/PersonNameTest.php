<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\PersonName;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PersonNameTest extends TestCase
{
    #[TestWith(['Ann', 'Ann'])]
    #[TestWith(['  Mary   Jane ', 'Mary Jane'], 'extra spaces')]
    #[TestWith(["\u{A0}Mary\u{A0}\tJane\n", 'Mary Jane'], 'other whitespace')]
    #[TestWith(['SMITH', 'Smith'], 'upper case')]
    #[TestWith(['smith', 'Smith'], 'lower case')]
    #[TestWith(["O'BRIEN", "O'Brien"], 'apostrophe')]
    #[TestWith(['o’brien', 'O’Brien'], 'curly apostrophe')]
    #[TestWith(['SMITH-JONES', 'Smith-Jones'], 'hyphen')]
    #[TestWith(['mary jane', 'Mary Jane'], 'two words')]
    #[TestWith(['J', 'J'], 'initial')]
    #[TestWith(['McDonald', 'McDonald'], 'mixed case is kept')]
    #[TestWith(['de Vries', 'de Vries'], 'lower case prefix is kept')]
    #[TestWith(['MĀKERE', 'Mākere'], 'macron')]
    #[TestWith(['ārohā', 'Ārohā'], 'macron first')]
    #[TestWith(["Ma\u{304}kere", "M\u{101}kere"], 'combining macron')]
    #[TestWith(['TUʻIPULOTU', 'Tuʻipulotu'], 'glottal stop')]
    #[TestWith(['李', '李'], 'script without case')]
    public function testNormalisesANameWithoutLosingCharacters(string $name, string $expected): void
    {
        self::assertSame($expected, PersonName::normalise($name));
        self::assertSame($expected, PersonName::normalise($expected), 'Normalising twice changes nothing');
    }
}

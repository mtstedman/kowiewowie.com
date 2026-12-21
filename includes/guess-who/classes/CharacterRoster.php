<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class CharacterRoster
{
    /** @param list<Character> $characters */
    private function __construct(private readonly array $characters)
    {
        $ids = [];
        $names = [];
        foreach ($characters as $character) {
            if (isset($ids[$character->id]) || isset($names[$character->name])) {
                throw new \InvalidArgumentException('Character ids and names must be unique.');
            }
            $ids[$character->id] = true;
            $names[$character->name] = true;
        }
    }

    public static function standard(): self
    {
        $rows = [
            ['arlo-finch', 'Arlo Finch', 'black', 'short', 'brown', false, false, false, true, false, 'light'],
            ['briar-vale', 'Briar Vale', 'brown', 'long', 'blue', true, false, false, false, false, 'medium'],
            ['cora-mirth', 'Cora Mirth', 'blond', 'curly', 'green', false, true, false, false, false, 'tan'],
            ['dax-hollow', 'Dax Hollow', null, 'bald', 'brown', true, true, false, true, false, 'dark'],
            ['elio-march', 'Elio March', 'red', 'short', 'blue', false, false, false, false, true, 'light'],
            ['freya-quill', 'Freya Quill', 'white', 'long', 'green', true, false, false, false, true, 'medium'],
            ['gideon-pike', 'Gideon Pike', 'black', 'curly', 'brown', false, true, false, true, true, 'tan'],
            ['hana-bloom', 'Hana Bloom', null, 'bald', 'blue', true, true, false, false, true, 'dark'],
            ['ira-moss', 'Ira Moss', 'brown', 'short', 'green', false, false, true, false, false, 'light'],
            ['juno-reed', 'Juno Reed', 'blond', 'long', 'brown', true, false, true, true, false, 'medium'],
            ['kellan-frost', 'Kellan Frost', 'red', 'curly', 'blue', false, true, true, false, false, 'tan'],
            ['luma-hart', 'Luma Hart', null, 'bald', 'green', true, true, true, false, false, 'dark'],
            ['milo-wren', 'Milo Wren', 'white', 'short', 'brown', false, false, true, true, true, 'light'],
            ['nia-cove', 'Nia Cove', 'black', 'long', 'blue', true, false, true, false, true, 'medium'],
            ['orin-lake', 'Orin Lake', 'brown', 'curly', 'green', false, true, true, false, true, 'tan'],
            ['petra-dawn', 'Petra Dawn', null, 'bald', 'brown', true, true, true, true, true, 'dark'],
            ['quinn-alder', 'Quinn Alder', 'blond', 'short', 'blue', false, false, false, false, false, 'light'],
            ['rhea-stone', 'Rhea Stone', 'red', 'long', 'green', true, false, false, false, false, 'medium'],
            ['soren-birch', 'Soren Birch', 'white', 'curly', 'brown', false, true, false, true, false, 'tan'],
            ['talia-fern', 'Talia Fern', null, 'bald', 'blue', true, true, false, false, false, 'dark'],
            ['ulric-gale', 'Ulric Gale', 'black', 'short', 'green', false, false, false, false, true, 'light'],
            ['vera-snow', 'Vera Snow', 'brown', 'long', 'brown', true, false, false, true, true, 'medium'],
            ['willa-ember', 'Willa Ember', 'blond', 'curly', 'blue', false, true, false, false, true, 'tan'],
            ['zane-brook', 'Zane Brook', null, 'bald', 'green', true, true, false, false, true, 'dark'],
        ];

        return new self(array_map(
            static fn (array $row): Character => Character::create(...$row),
            $rows,
        ));
    }

    /** @return list<Character> */
    public function all(): array
    {
        return $this->characters;
    }

    public function get(string $id): Character
    {
        foreach ($this->characters as $character) {
            if ($character->id === $id) {
                return $character;
            }
        }

        throw new \InvalidArgumentException('Unknown character: ' . $id);
    }
}

<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

final class QuestionCatalogue
{
    /** @param list<Question> $questions */
    private function __construct(private readonly array $questions)
    {
    }

    public static function standard(): self
    {
        return new self([
            HairColorQuestion::create('black'),
            HairColorQuestion::create('brown'),
            HairColorQuestion::create('blond'),
            HairColorQuestion::create('red'),
            HairColorQuestion::create('white'),
            HairStyleQuestion::create('short'),
            HairStyleQuestion::create('long'),
            HairStyleQuestion::create('curly'),
            HairStyleQuestion::create('bald'),
            EyeColorQuestion::create('brown'),
            EyeColorQuestion::create('blue'),
            EyeColorQuestion::create('green'),
            AccessoryQuestion::create('glasses'),
            AccessoryQuestion::create('hat'),
            AccessoryQuestion::create('earrings'),
            FacialHairQuestion::create('beard'),
            FacialHairQuestion::create('moustache'),
        ]);
    }

    /** @return list<Question> */
    public function all(): array
    {
        return $this->questions;
    }

    public function get(string $id): Question
    {
        foreach ($this->questions as $question) {
            if ($question->id === $id) {
                return $question;
            }
        }

        throw new \InvalidArgumentException('Unknown question: ' . $id);
    }
}

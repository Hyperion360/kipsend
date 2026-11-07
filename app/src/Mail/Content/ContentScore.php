<?php // app/src/Mail/Content/ContentScore.php
namespace App\Mail\Content;

/**
 * One scoring result. Higher is better. Only category counts are meant to be stored;
 * the flagged phrases (at most five) travel in the API response and are never persisted.
 */
final class ContentScore
{
    public const GREAT = 'Great';
    public const OKAY = 'Okay';
    public const POOR = 'Poor';
    public const MAX_FLAGGED = 5;

    /** @var array<string,int> */
    public readonly array $categories;
    /** @var list<string> */
    public readonly array $flagged;

    /**
     * @param array<string,int> $categories category name => number of matches
     * @param list<string>      $flagged    sample of matched phrases
     */
    public function __construct(public readonly int $score, public readonly string $rating, array $categories = [], array $flagged = [])
    {
        if ($score < 0 || $score > 100) throw new \InvalidArgumentException('A score is between 0 and 100.');
        if (!in_array($rating, [self::GREAT, self::OKAY, self::POOR], true)) throw new \InvalidArgumentException('A rating is Great, Okay or Poor.');
        $clean = [];
        foreach ($categories as $name => $n) {
            if ((int) $n > 0) $clean[(string) $name] = (int) $n;
        }
        $this->categories = $clean;
        $this->flagged = array_slice(array_values(array_map('strval', $flagged)), 0, self::MAX_FLAGGED);
    }

    /** The shape returned to the sender in the API response. @return array<string,mixed> */
    public function toArray(): array
    {
        return ['score' => $this->score, 'rating' => $this->rating, 'categories' => (object) $this->categories, 'flagged' => $this->flagged];
    }
}

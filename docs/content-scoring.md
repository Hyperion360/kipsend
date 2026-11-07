# Content Scoring

Kipsend can rate the wording of each message before it is sent. The rating is advisory: it is a heuristic that guesses how spammy the copy reads. It does not replace SPF, DKIM, DMARC, a clean sending reputation or consent from your recipients, and a good score does not make a message safe to send.

Scoring is off until you name a scorer.

## Turn It On

Set these in the environment file (see `deploy/env.example`):

```
KIPSEND_CONTENT_SCORER=App\Mail\Content\PhraseListScorer
KIPSEND_SPAM_PHRASES_FILE=/etc/kipsend/phrases.json
```

If `KIPSEND_CONTENT_SCORER` names a class that does not exist, or one that does not implement `App\Mail\Content\ContentScorer`, the app refuses to start and says why. Unset means disabled.

Scoring a message never stops it from being sent. If the scorer throws, Kipsend logs the error class (never the message text) and sends the message unscored.

## The Phrase List

Kipsend ships no phrases. You supply a JSON file:

```json
{"categories": {
  "urgency": ["closing bell"],
  "money": ["cash prize"],
  "shady": ["hidden doorway"],
  "overpromise": ["certain triumph"],
  "unnatural": ["greetings dear"]
}}
```

Matching is case-insensitive and respects word boundaries, so a phrase never fires inside a longer word. Runs of spaces or line breaks inside a phrase match any whitespace. HTML is stripped (tags, attributes, styles, scripts and comments) before matching. The text part is scored when a message has one, otherwise the HTML part.

Category names are yours to choose. Two pairs carry extra weight in the formula below: `money` with `shady`, and `urgency` with `overpromise`. If the file is missing, unreadable or not valid JSON, the scorer turns itself off and logs one warning.

## The Formula

1. Each match adds 1 point. A match in the subject adds 1 more, so subject matches count double.
2. Add 20 once if any `money` or `shady` phrase matched.
3. Add 10 once if any `urgency` or `overpromise` phrase matched.
4. The raw total is clamped to 0 through 100, and the score is 100 minus that. Higher is better.
5. Rating by raw total: above 20 is Poor, above 5 is Okay, otherwise Great.

## Plugging In Your Own Scorer

Implement the interface and point `KIPSEND_CONTENT_SCORER` at your class. Its constructor receives the `kipsend` config array, or nothing if it declares no parameters.

```php
interface ContentScorer
{
    public function score(string $subject, ?string $text, ?string $html): ?ContentScore;
}
```

Return a `ContentScore` (score 0 to 100, rating `Great`, `Okay` or `Poor`, category counts, and up to five flagged phrases), or `null` for no opinion.

## Per-Key Policy

Each API key has a policy, set on the API Keys screen:

- **Off** (the default). The message is sent. The score is stored and shown in the dashboard, but the API response is unchanged. Keep this for transactional mail such as password resets.
- **Warn**. The 202 response carries `content` (score, rating, category counts, flagged phrases) and, when the rating is Poor, a `warnings` entry with code `content_poor`.
- **Block**. A score under the key's minimum (default 40) is refused with HTTP 422, code `content_flagged`, and the score, categories and flagged phrases under `error.details`. Nothing is recorded or sent. A score at or above the minimum goes out with the same `content` block as Warn.

## What Is Stored

Each message row keeps the score, the rating and the category counts. The matched phrases are returned to the sender in the API response only. They are never written to the database or the logs.

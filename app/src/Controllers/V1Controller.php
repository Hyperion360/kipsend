<?php // app/src/Controllers/V1Controller.php
namespace App\Controllers;
use App\Mail\{ApiError, ApiKeys, Idempotency, SendService};
use Kip\{Database, Http\Request, Http\Response};
use Kip\Routing\{Json, Post};

/** The bearer-token API: POST /v1/send, GET /v1/messages/{id}. */
final class V1Controller
{
    public function __construct(private Request $request, private ApiKeys $keys, private SendService $service, private Database $db, private Idempotency $idempotency) {}

    #[Post]
    #[Json]
    public function send(): Response
    {
        try {
            $key = $this->keys->authenticate($this->request->header('authorization'));
            if ($key === null) throw new ApiError(401, 'unauthorized', 'Send a valid API key as: Authorization: Bearer ks_...');
            $in = $this->request->json();
            if ($in === null) throw new ApiError(400, 'invalid_json', 'The request body must be a JSON object.');
            $idem = $this->request->header('idempotency-key');
            if ($idem === null || $idem === '') return self::json($this->service->send($key, $in), 202);
            // Only now, after authentication and the body check, so an unauthenticated caller creates no rows.
            $keyId = (int) $key['id'];
            $replay = $this->idempotency->begin($keyId, $idem, $this->request->body);
            if ($replay !== null) return new Response($replay, 202, ['Content-Type' => 'application/json', 'Idempotent-Replayed' => 'true']);
            try {
                $body = json_encode($this->service->send($key, $in), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (ApiError $e) {
                // No ApiError is thrown after a handoff (the two skip errors, recipient_suppressed and
                // recipient_domain_invalid, record rows but send nothing), so a fixed retry is safe.
                $this->idempotency->release($keyId, $idem); // a fixed retry may go through
                throw $e;
            } catch (\Throwable $e) {
                // Any other failure before the first handoff sent nothing, so free the key. After a handoff the row
                // stays reserved: a retry gets 409, never a second send.
                if (!$this->service->handoffStarted()) $this->idempotency->release($keyId, $idem);
                throw $e;
            }
            $this->idempotency->complete($keyId, $idem, $body);
            return new Response($body, 202, ['Content-Type' => 'application/json']);
        } catch (ApiError $e) {
            return self::json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()] + ($e->details !== [] ? ['details' => $e->details] : [])], $e->status, $e->headers);
        }
    }

    #[Json]
    public function messages(string $id = ''): Response
    {
        $key = $this->keys->authenticate($this->request->header('authorization'));
        if ($key === null) return self::json(['error' => ['code' => 'unauthorized', 'message' => 'Send a valid API key.']], 401);
        // Scoped to the calling key, so one key cannot read another key's mail.
        $row = $this->db->one(
            'SELECT id, public_id, from_email, to_email, subject, status, detail, created_at, updated_at, spam_score, spam_rating, spam_categories
               FROM messages WHERE public_id = ? AND api_key_id = ?',
            [$id, $key['id']]
        );
        if ($row === null) return self::json(['error' => ['code' => 'not_found', 'message' => 'No such message.']], 404);
        $events = $this->db->all(
            'SELECT recipient, kind, type, dsn, smtp_reply, relay, event_at FROM message_events WHERE message_id = ? ORDER BY event_at, id LIMIT 200',
            [$row['id']]
        );
        $out = ['id' => $row['public_id']] + array_diff_key($row, ['id' => 1, 'spam_score' => 1, 'spam_rating' => 1, 'spam_categories' => 1]);
        $out['events'] = $events;
        // The stored result of the wording check; category counts only, the phrases are never kept.
        $out['content'] = $row['spam_score'] === null ? null : [
            'score' => (int) $row['spam_score'], 'rating' => $row['spam_rating'],
            'categories' => (object) (json_decode((string) $row['spam_categories'], true) ?: []),
        ];
        return self::json($out);
    }

    /**
     * @param array<array-key,mixed> $data
     * @param array<string,string> $headers
     */
    private static function json(array $data, int $status = 200, array $headers = []): Response
    {
        return new Response(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $status, ['Content-Type' => 'application/json'] + $headers);
    }
}

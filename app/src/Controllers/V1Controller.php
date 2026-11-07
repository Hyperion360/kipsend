<?php // app/src/Controllers/V1Controller.php
namespace App\Controllers;
use App\Mail\{ApiError, ApiKeys, SendService};
use Kip\{Database, Http\Request, Http\Response};
use Kip\Routing\{Json, Post};

/** The bearer-token API: POST /v1/send, GET /v1/messages/{id}. */
final class V1Controller
{
    public function __construct(private Request $request, private ApiKeys $keys, private SendService $service, private Database $db) {}

    #[Post]
    #[Json]
    public function send(): Response
    {
        try {
            $key = $this->keys->authenticate($this->request->header('authorization'));
            if ($key === null) throw new ApiError(401, 'unauthorized', 'Send a valid API key as: Authorization: Bearer ks_...');
            $in = $this->request->json();
            if ($in === null) throw new ApiError(400, 'invalid_json', 'The request body must be a JSON object.');
            return self::json($this->service->send($key, $in), 202);
        } catch (ApiError $e) {
            return self::json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()] + ($e->details !== [] ? ['details' => $e->details] : [])], $e->status);
        }
    }

    #[Json]
    public function messages(string $id = ''): Response
    {
        $key = $this->keys->authenticate($this->request->header('authorization'));
        if ($key === null) return self::json(['error' => ['code' => 'unauthorized', 'message' => 'Send a valid API key.']], 401);
        $row = $this->db->one(
            'SELECT public_id, from_email, to_email, subject, status, detail, created_at, updated_at FROM messages WHERE public_id = ? AND api_key_id = ?',
            [$id, $key['id']]
        );
        if ($row === null) return self::json(['error' => ['code' => 'not_found', 'message' => 'No such message.']], 404);
        return self::json(['id' => $row['public_id']] + $row);
    }

    /** @param array<array-key,mixed> $data */
    private static function json(array $data, int $status = 200): Response
    {
        return new Response(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json']);
    }
}

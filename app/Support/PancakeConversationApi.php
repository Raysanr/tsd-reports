<?php

namespace App\Support;

use App\Models\PancakePageToken;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ported from call-tracker (merged into one app 2026-08-12), unmodified.
 *
 * Talks to Pancake's REAL conversations/messages API — confirmed against
 * the actual OpenAPI spec published at developer.pancake.biz. This is a
 * completely different host/auth scheme from the pos.pages.fm orders API
 * used elsewhere in this app:
 *
 *   - Base URL: https://pages.fm/api/public_api/v1 (NOT pos.pages.fm)
 *   - Auth: a page_access_token query param (NOT api_key) — obtained by
 *     exchanging the personal pancake_access_token (a "UserAccessToken",
 *     valid ~90 days) via POST /pages/{page_id}/generate_page_access_token.
 *     The resulting page_access_token does not expire, so it's cached in
 *     pancake_page_tokens rather than re-generated on every call.
 *
 * Message HISTORY is genuinely only available here — Pancake's POS orders
 * API has no concept of a chat thread. TAGS are a different story: this
 * class used to also read/write a page's Messenger-conversation-scoped tag
 * catalog, but that turned out to be the WRONG resource for anything meant
 * to be visible in Pancake POS's own "Add tag" UI or to reporting's own
 * sync — both of those read the real POS ORDER tag catalog instead (see
 * PancakeOrderTagApi). Confirmed live: a real page's conversation tag
 * catalog and its POS order tag catalog share none of the same tag names.
 */
class PancakeConversationApi
{
    private const USER_TOKEN_BASE = 'https://pages.fm/api/v1';
    private const PAGE_API_BASE   = 'https://pages.fm/api/public_api/v1';

    /**
     * Returns a working page_access_token for $pageId, generating and
     * caching one from the personal access token if none is cached yet.
     * Null if there's no personal token configured or generation fails —
     * every caller below treats that as "feature unavailable", not fatal.
     */
    public function getPageAccessToken(string $pageId): ?string
    {
        $cached = PancakePageToken::where('page_id', $pageId)->first();
        if ($cached) {
            return $cached->page_access_token;
        }

        $userToken = Setting::get('pancake_access_token', '');
        if (empty($userToken)) {
            return null;
        }

        try {
            // Per spec: page_id and access_token are BOTH query parameters
            // here, not a JSON body (this endpoint has no requestBody at
            // all) — confirmed live: sending them as a body made Pancake
            // reply 200 with {"success":false,"message":"Invalid access_token"}
            // even with a genuinely valid token, because it never saw either
            // param at all.
            $response = Http::timeout(10)
                ->withOptions(['query' => ['page_id' => $pageId, 'access_token' => $userToken]])
                ->post(self::USER_TOKEN_BASE . "/pages/{$pageId}/generate_page_access_token");

            if (!$response->successful()) {
                Log::warning('PancakeConversationApi: generate_page_access_token failed', [
                    'page_id' => $pageId, 'status' => $response->status(), 'body' => $response->body(),
                ]);
                return null;
            }

            $body = $response->json();
            // Response shape isn't documented beyond "200: Token generated
            // successfully" — check the field names actually seen in
            // practice first, then fall back defensively.
            $token = $body['page_access_token']
                ?? $body['data']['page_access_token']
                ?? $body['access_token']
                ?? null;

            if (!$token) {
                Log::warning('PancakeConversationApi: no token field found in generate_page_access_token response', ['page_id' => $pageId, 'body' => $body]);
                return null;
            }

            PancakePageToken::updateOrCreate(['page_id' => $pageId], ['page_access_token' => $token]);

            return $token;
        } catch (\Throwable $e) {
            Log::warning('PancakeConversationApi: generate_page_access_token threw', ['page_id' => $pageId, 'message' => $e->getMessage()]);
            return null;
        }
    }

    /** Forces a fresh page_access_token even if one is cached — for when
     *  the cached one has been manually revoked/rotated in Pancake. */
    public function refreshPageAccessToken(string $pageId): ?string
    {
        PancakePageToken::where('page_id', $pageId)->delete();
        return $this->getPageAccessToken($pageId);
    }

    /**
     * Returns ['success' => bool, 'messages' => [...], 'error' => ?string].
     * $messages is Pancake's raw message objects, oldest first (confirmed
     * live, 2026-09-17 — the conversation modal's own reverse() based on an
     * earlier "newest first" assumption here rendered threads upside down)
     * — the caller/view decides how to render them.
     */
    public function getMessages(string $pageId, string $conversationId): array
    {
        $token = $this->getPageAccessToken($pageId);
        if (!$token) {
            return ['success' => false, 'messages' => [], 'error' => 'No Pancake access token configured — add one in Settings.'];
        }

        $result = $this->fetchMessages($pageId, $conversationId, $token);

        // Pancake replies HTTP 200 with {"success":false,"error_code":105,
        // "message":"access_token renewed please use new access_token"} for
        // a cached page_access_token it has since rotated server-side —
        // response()->successful() alone can't see this, so without this
        // check a stale-token conversation silently rendered as "no
        // messages yet" instead of the real cause. One retry with a freshly
        // generated token covers the common case (token rotated since we
        // cached it); a second failure is treated as a real error.
        if ($result['staleToken']) {
            $fresh = $this->refreshPageAccessToken($pageId);
            if ($fresh) {
                $result = $this->fetchMessages($pageId, $conversationId, $fresh);
            }
        }

        return ['success' => $result['success'], 'messages' => $result['messages'], 'error' => $result['error']];
    }

    /**
     * The conversation's Messenger tags, the "Pancake tags:" row in Pancake
     * POS's own Customer card (explicit request, 2026-12-09) — a different
     * catalog from the POS ORDER tags (see the class comment), read-only
     * here. Returns [['name' => ..., 'color' => ?string], ...]; [] when the
     * page has no token, nothing is tagged, or Pancake's reply carries no
     * tag field this recognises. Cached 60 s per conversation.
     *
     * Confirmed live (2026-12-09 prod probe): the messages reply has no
     * conversation-level tag field; the tags live on the customer,
     * `customers[].tags`, as ids into the page catalog GET /pages/{id}/tags
     * ({tags: [{id, text, color, lighten_color}]}). Every customer on the
     * conversation is read, duplicates dropped. Tag objects
     * ({id,text|name,color}) are accepted too, and the old top-level spots
     * are still tried as a fallback; the reply's keys are logged once a
     * day when no tag field is found at all.
     */
    public function getConversationTags(string $pageId, string $conversationId): array
    {
        return Cache::remember("pancake_conv_tags.{$pageId}.{$conversationId}", 60, function () use ($pageId, $conversationId) {
            $body = $this->pageGet($pageId, "/conversations/{$conversationId}/messages");
            if ($body === null) {
                return [];
            }

            $refs = null;
            $customerTags = collect($body['customers'] ?? [])->filter(fn ($c) => is_array($c) && is_array($c['tags'] ?? null));
            if ($customerTags->isNotEmpty()) {
                $refs = $customerTags->flatMap(fn ($c) => $c['tags'])->all();
            }
            foreach ($refs === null ? [$body['tags'] ?? null, $body['conversation']['tags'] ?? null, $body['conv_tags'] ?? null] : [] as $candidate) {
                if (is_array($candidate)) {
                    $refs = $candidate;
                    break;
                }
            }
            if ($refs === null) {
                if (Cache::add('pancake_conv_tags.logged.' . today()->toDateString(), 1, now()->endOfDay())) {
                    Log::info('PancakeConversationApi: no conversation tag field found', ['page_id' => $pageId, 'keys' => array_keys($body)]);
                }
                return [];
            }

            $catalog = null;
            $tags = [];
            foreach ($refs as $ref) {
                if (is_array($ref)) {
                    $ref = $ref['tag'] ?? $ref;
                    $name = $ref['text'] ?? $ref['name'] ?? null;
                    $color = $ref['color'] ?? null;
                    if ($name === null && isset($ref['id'])) {
                        $catalog ??= $this->pageTagCatalog($pageId);
                        [$name, $color] = $catalog[(string) $ref['id']] ?? [null, null];
                    }
                } else {
                    $catalog ??= $this->pageTagCatalog($pageId);
                    [$name, $color] = $catalog[(string) $ref] ?? [null, null];
                }
                if ($name !== null && $name !== '') {
                    $tags[] = ['name' => (string) $name, 'color' => is_string($color) && $color !== '' ? $color : null];
                }
            }

            return array_values(collect($tags)->unique('name')->all());
        });
    }

    /** The page's Messenger tag catalog, id => [name, color]. Cached 10 min. */
    private function pageTagCatalog(string $pageId): array
    {
        return Cache::remember("pancake_page_tag_catalog.{$pageId}", 600, function () use ($pageId) {
            $body = $this->pageGet($pageId, '/tags') ?? [];
            $list = $body['tags'] ?? $body['data'] ?? (array_is_list($body) ? $body : []);
            $out = [];
            foreach ((array) $list as $t) {
                if (is_array($t) && isset($t['id'])) {
                    $out[(string) $t['id']] = [$t['text'] ?? $t['name'] ?? null, $t['color'] ?? $t['lighten_color'] ?? null];
                }
            }

            return $out;
        });
    }

    /** GET on the page API with the same one-shot stale-token retry as
     *  getMessages(). Decoded body, or null on any failure (logged). */
    private function pageGet(string $pageId, string $path): ?array
    {
        $token = $this->getPageAccessToken($pageId);
        for ($attempt = 0; $token && $attempt < 2; $attempt++) {
            try {
                $response = Http::timeout(10)->get(self::PAGE_API_BASE . "/pages/{$pageId}{$path}", ['page_access_token' => $token]);
                $body = $response->json();
                if ($response->successful() && is_array($body) && ($body['success'] ?? true) !== false) {
                    return $body;
                }
                if (is_array($body) && ($body['error_code'] ?? null) === 105 && $attempt === 0) {
                    $token = $this->refreshPageAccessToken($pageId);
                    continue;
                }
                Log::warning('PancakeConversationApi: page GET failed', ['page_id' => $pageId, 'path' => $path, 'status' => $response->status()]);
            } catch (\Throwable $e) {
                Log::warning('PancakeConversationApi: page GET threw', ['page_id' => $pageId, 'path' => $path, 'message' => $e->getMessage()]);
            }
            break;
        }

        return null;
    }

    /**
     * Sends a plain-text inbox reply to the customer (explicit request,
     * 2026-10-16: reply back from the conversation modal). Uses the spec's
     * InboxMessage shape — POST .../messages with {action: reply_inbox,
     * message} — text only, no content_ids (the two are mutually exclusive
     * per spec). Returns ['success' => bool, 'id' => ?string, 'error' => ?string].
     * Same stale-token retry as getMessages(): Pancake signals a rotated
     * page_access_token via HTTP 200 + success:false + error_code 105.
     */
    public function sendMessage(string $pageId, string $conversationId, string $text): array
    {
        $token = $this->getPageAccessToken($pageId);
        if (!$token) {
            return ['success' => false, 'id' => null, 'error' => 'No Pancake access token configured — add one in Settings.'];
        }

        $result = $this->postMessage($pageId, $conversationId, $text, $token);

        if ($result['staleToken']) {
            $fresh = $this->refreshPageAccessToken($pageId);
            if ($fresh) {
                $result = $this->postMessage($pageId, $conversationId, $text, $fresh);
            }
        }

        return ['success' => $result['success'], 'id' => $result['id'], 'error' => $result['error']];
    }

    /**
     * @return array{success: bool, id: ?string, error: ?string, staleToken: bool}
     */
    private function postMessage(string $pageId, string $conversationId, string $text, string $token): array
    {
        try {
            $response = Http::timeout(15)
                ->withOptions(['query' => ['page_access_token' => $token]])
                ->post(self::PAGE_API_BASE . "/pages/{$pageId}/conversations/{$conversationId}/messages", [
                    'action'  => 'reply_inbox',
                    'message' => $text,
                ]);

            if (!$response->successful()) {
                Log::warning('PancakeConversationApi: sendMessage failed', ['page_id' => $pageId, 'conversation_id' => $conversationId, 'status' => $response->status(), 'body' => $response->body()]);
                return ['success' => false, 'id' => null, 'error' => "Pancake returned HTTP {$response->status()}.", 'staleToken' => false];
            }

            $body = $response->json();

            // Per spec, HTTP 200 does NOT mean sent — only success:true does.
            if (($body['success'] ?? false) !== true) {
                $staleToken = ($body['error_code'] ?? null) === 105;
                Log::warning('PancakeConversationApi: sendMessage returned success=false', ['page_id' => $pageId, 'conversation_id' => $conversationId, 'body' => $body]);
                return ['success' => false, 'id' => null, 'error' => $body['message'] ?? $body['message_code'] ?? 'Pancake rejected this message.', 'staleToken' => $staleToken];
            }

            return ['success' => true, 'id' => $body['id'] ?? null, 'error' => null, 'staleToken' => false];
        } catch (\Throwable $e) {
            Log::warning('PancakeConversationApi: sendMessage threw', ['page_id' => $pageId, 'message' => $e->getMessage()]);
            return ['success' => false, 'id' => null, 'error' => $e->getMessage(), 'staleToken' => false];
        }
    }

    /**
     * @return array{success: bool, messages: array, error: ?string, staleToken: bool}
     */
    private function fetchMessages(string $pageId, string $conversationId, string $token): array
    {
        try {
            $response = Http::timeout(15)->get(self::PAGE_API_BASE . "/pages/{$pageId}/conversations/{$conversationId}/messages", [
                'page_access_token' => $token,
            ]);

            if (!$response->successful()) {
                Log::warning('PancakeConversationApi: getMessages failed', ['page_id' => $pageId, 'conversation_id' => $conversationId, 'status' => $response->status()]);
                return ['success' => false, 'messages' => [], 'error' => "Pancake returned HTTP {$response->status()}.", 'staleToken' => false];
            }

            $body = $response->json();

            if (($body['success'] ?? true) === false) {
                $staleToken = ($body['error_code'] ?? null) === 105;
                Log::warning('PancakeConversationApi: getMessages returned success=false', ['page_id' => $pageId, 'conversation_id' => $conversationId, 'body' => $body]);
                return ['success' => false, 'messages' => [], 'error' => $body['message'] ?? 'Pancake rejected this request.', 'staleToken' => $staleToken];
            }

            return ['success' => true, 'messages' => $body['messages'] ?? [], 'error' => null, 'staleToken' => false];
        } catch (\Throwable $e) {
            Log::warning('PancakeConversationApi: getMessages threw', ['page_id' => $pageId, 'message' => $e->getMessage()]);
            return ['success' => false, 'messages' => [], 'error' => $e->getMessage(), 'staleToken' => false];
        }
    }
}

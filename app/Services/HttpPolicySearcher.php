<?php

namespace App\Services;

use App\Contracts\PolicySearcher;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class HttpPolicySearcher implements PolicySearcher
{
    public function search(User $user, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new InvalidArgumentException('query must not be empty');
        }
        $key = config('policy.key');
        if (! $key) {
            throw new PolicySearchException('policy search is not configured');
        }

        try {
            // Company and role come from the logged-in user. The model can never change them.
            $response = Http::withHeaders(['X-Service-Key' => $key])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(30)
                ->post(rtrim((string) config('policy.url'), '/').'/search', [
                    'company_id' => (int) $user->company_id,
                    'role' => $user->role,
                    'query' => mb_substr($query, 0, 500),
                    'k' => (int) config('policy.top_k', 4),
                ]);
        } catch (ConnectionException $e) {
            throw new PolicySearchException('policy search is not available right now', previous: $e);
        }

        if ($response->failed()) {
            throw new PolicySearchException('policy search is not available right now');
        }

        $minScore = (float) config('policy.min_score', 0.0);
        $maxChars = (int) config('policy.max_chars', 900);

        $rows = [];
        foreach ($response->json('results', []) as $r) {
            if ((float) ($r['score'] ?? 0) < $minScore) {
                continue;
            }
            $rows[] = [
                'document' => ($r['title'] ?? '') !== '' ? $r['title'] : ($r['file'] ?? ''),
                'file' => $r['file'] ?? '',
                'pages' => $r['pages'] ?? '',
                'section' => $r['section'] ?? '',
                'effective_date' => $r['effective_date'] ?? '',
                'score' => $r['score'] ?? null,
                'text' => mb_substr((string) ($r['text'] ?? ''), 0, $maxChars),
            ];
        }

        return $rows;
    }
}

<?php

namespace App\Services;

use App\Models\PolicyDocument;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The portal's calls to the internal policy service. The company always comes from the document row. */
class PolicyServiceClient
{
    /** Read an uploaded PDF into pages (text layer, or OCR). Nothing is indexed. Returns [pages, method]. */
    public function extract(string $fileName, string $bytes): array
    {
        $json = $this->send(fn (PendingRequest $http) => $http->post($this->url('/extract'), [
            'file_name' => $fileName,
            'content_base64' => base64_encode($bytes),
        ]), timeout: 300);

        $pages = array_map(
            fn ($p) => ['page' => (int) $p['page'], 'text' => (string) $p['text']],
            $json['pages'] ?? [],
        );
        $method = in_array('ocr', array_column($json['pages'] ?? [], 'method'), true) ? 'ocr' : 'text';

        return [$pages, $method];
    }

    /** Put a reviewed document into the search index, replacing the old version of the same file. */
    public function ingest(PolicyDocument $doc, array $pages): int
    {
        $json = $this->send(fn (PendingRequest $http) => $http->post($this->url('/ingest'), [
            'company_id' => (int) $doc->company_id,
            'file_name' => $doc->file_name,
            'title' => $doc->title,
            'visibility' => $doc->visibility,
            'effective_date' => $doc->effective_date ? $doc->effective_date->toDateString() : '',
            'pages' => $pages,
        ]), timeout: 120);

        return (int) ($json['chunks'] ?? 0);
    }

    public function delete(PolicyDocument $doc): void
    {
        $this->send(fn (PendingRequest $http) => $http->post($this->url('/documents/delete'), [
            'company_id' => (int) $doc->company_id,
            'file_name' => $doc->file_name,
        ]), timeout: 30);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('policy.url'), '/').$path;
    }

    private function send(Closure $call, int $timeout): array
    {
        $key = config('policy.key');
        if (! $key) {
            throw new PolicyServiceException('the policy service key is not configured');
        }

        try {
            /** @var Response $response */
            $response = $call(Http::withHeaders(['X-Service-Key' => $key])->acceptJson()->connectTimeout(5)->timeout($timeout));
        } catch (ConnectionException) {
            throw new PolicyServiceException('the policy service is not available right now');
        }

        if ($response->failed()) {
            $detail = $response->json('detail');
            throw new PolicyServiceException(is_string($detail) && $detail !== ''
                ? mb_substr($detail, 0, 200)
                : 'the policy service returned an error ('.$response->status().')');
        }

        return $response->json() ?? [];
    }
}

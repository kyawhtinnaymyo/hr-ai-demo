<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Contracts\PolicySearcher;
use App\Models\User;
use App\Services\HttpPolicySearcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class SearchPolicy implements Tool
{
    public function __construct(private User $user, private ?PolicySearcher $searcher = null)
    {
        $this->searcher ??= new HttpPolicySearcher();
    }

    public function description(): Stringable|string
    {
        return 'Search the company\'s official policy documents (leave policy and other rules). '
            . 'Use for questions about rules and procedures as written: how many days are allowed, how to apply, '
            . 'who approves, how far ahead to apply, what happens if rules are broken. '
            . 'Not for a person\'s own balance or requests (use the other tools for that). '
            . 'Argument: query is a short search phrase in the user\'s own words. '
            . 'The result is a list of sections, each with its document, pages and section name.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = ['query' => (string) ($request['query'] ?? '')];

        return ToolLog::run('search_policy', $this->user, $args, fn () => $this->searcher->search($this->user, $args['query']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required(),
        ];
    }
}

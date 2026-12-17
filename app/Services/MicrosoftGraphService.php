<?php

namespace App\Services;

use Exception;
use Microsoft\Graph\Generated\Models\User;
use Microsoft\Graph\Generated\Users\UsersRequestBuilderGetRequestConfiguration;
use Microsoft\Graph\GraphServiceClient;

class MicrosoftGraphService
{
    /**
     * @param  list<string>  $emailDomains  Only return users whose email is in one of these domains; empty for no restriction
     */
    public function __construct(
        public GraphServiceClient $client,
        public array $emailDomains = [],
    ) {}

    /**
     * Search the directory for users by name or email
     *
     * Graph's $search matches the start of each word, so "carb" finds
     * "Josiah Carberry" and "josiah.carberry@example.com".
     *
     * @return User[]
     *
     * @throws Exception
     */
    public function searchUsers(string $term): array
    {
        $term = $this->escapeSearchTerm($term);

        $params = UsersRequestBuilderGetRequestConfiguration::createQueryParameters();
        $params->top = 20;
        $params->count = true;
        $params->search = "\"displayName:{$term}\" OR \"mail:{$term}\"";

        $domainFilters = collect($this->emailDomains)
            ->map(fn (string $domain): string => trim($domain))
            ->filter()
            ->map(fn (string $domain): string => "endswith(mail, '{$this->escapeODataString('@'.$domain)}')");

        if ($domainFilters->isNotEmpty()) {
            $params->filter = $domainFilters->count() === 1
                ? $domainFilters->first()
                : '('.$domainFilters->implode(' or ').')';
        }

        $config = new UsersRequestBuilderGetRequestConfiguration;
        // $search and endswith() are advanced queries: Graph requires this header for them
        $config->headers = ['ConsistencyLevel' => 'eventual'];
        $config->queryParameters = $params;

        return $this->client->users()->get($config)->wait()->getValue() ?? [];
    }

    /**
     * Escape a value placed inside a double-quoted $search clause
     */
    protected function escapeSearchTerm(string $term): string
    {
        return addcslashes($term, '"\\');
    }

    /**
     * Escape a value placed inside a single-quoted OData string literal
     */
    protected function escapeODataString(string $value): string
    {
        return str_replace("'", "''", $value);
    }
}

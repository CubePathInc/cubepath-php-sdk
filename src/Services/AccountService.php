<?php

namespace Cubepath\Services;

use Cubepath\APIError;
use Cubepath\CubepathClient;

class AccountService
{
    private CubepathClient $client;

    public function __construct(CubepathClient $client)
    {
        $this->client = $client;
    }

    /**
     * The account behind the token (`GET /account/me`, scope `account:read`).
     *
     * `project_access` tells which projects the token reaches: `mode` is `all` (every project of the organization)
     * or `selected`, `projects` lists `id`, `name` and `role` (the level of a collaborator, null otherwise) and
     * `token_limited` is true when the token itself is limited to projects.
     *
     * @return array The profile; `project_access` is only there when the API sends it
     * @throws APIError
     */
    public function me(): array
    {
        return $this->client->get('/account/me');
    }
}

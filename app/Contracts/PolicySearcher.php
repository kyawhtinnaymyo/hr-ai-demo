<?php

namespace App\Contracts;

use App\Models\User;

/**
 * Policy search behind one interface. Today: the Python policy service.
 * Later: pgvector inside HR Lite. The agent and the tool do not change.
 */
interface PolicySearcher
{
    /** Sections of the policy documents this user may see, best match first. */
    public function search(User $user, string $query): array;
}

<?php

namespace App\Policies;

use App\Models\Catalog\ProductIntakeQueue;
use App\Models\User\User;

class ProductIntakeQueuePolicy
{
    /**
     * Determine if the user can view the queue item.
     */
    public function view(User $user, ProductIntakeQueue $queueItem): bool
    {
        return $this->sameTeam($user, $queueItem);
    }

    /**
     * Determine if the user can update the queue item.
     */
    public function update(User $user, ProductIntakeQueue $queueItem): bool
    {
        return $this->sameTeam($user, $queueItem);
    }

    /**
     * Determine if the user can delete the queue item.
     */
    public function delete(User $user, ProductIntakeQueue $queueItem): bool
    {
        return $this->sameTeam($user, $queueItem);
    }

    /**
     * Queue items are team-scoped. A user with no current team matches nothing (a null team
     * must never equal a null team_id).
     */
    private function sameTeam(User $user, ProductIntakeQueue $queueItem): bool
    {
        return $user->current_team_id !== null
            && (int) $user->current_team_id === (int) $queueItem->team_id;
    }
}

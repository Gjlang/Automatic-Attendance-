<?php

namespace App\Policies;

use App\Models\Loan;
use App\Models\User;

class LoanPolicy
{
    /** The borrower, or an approver acting on their behalf. */
    public function return(User $user, Loan $loan): bool
    {
        return $loan->user_id === $user->id || $user->can('approve-loans');
    }

    public function cancel(User $user, Loan $loan): bool
    {
        return $this->return($user, $loan);
    }
}

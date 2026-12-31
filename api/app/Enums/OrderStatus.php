<?php

namespace App\Enums;

/**
 * Máquina de estados explícita. Transições fora daqui são recusadas com invalid_transition.
 */
enum OrderStatus: string
{
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Rejected = 'rejected';

    /** @return array<int, self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::PendingApproval => [self::Approved, self::Rejected],
            self::Approved => [self::Processing],
            self::Processing => [self::Shipped],
            self::Shipped, self::Rejected => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }
}

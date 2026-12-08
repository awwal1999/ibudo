<?php

namespace App\Modules\Portfolio\Access;

use App\Modules\Portfolio\Models\Landlord;
use LogicException;

final class CurrentLandlord
{
    private ?Landlord $landlord = null;

    public function set(Landlord $landlord): void
    {
        $this->landlord = $landlord;
    }

    public function clear(): void
    {
        $this->landlord = null;
    }

    public function get(): Landlord
    {
        return $this->landlord ?? throw new LogicException('No current landlord has been resolved.');
    }

    public function id(): ?int
    {
        return $this->landlord?->id;
    }

    public function isResolved(): bool
    {
        return $this->landlord !== null;
    }
}

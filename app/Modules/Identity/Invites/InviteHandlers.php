<?php

namespace App\Modules\Identity\Invites;

use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Enums\Role;
use Illuminate\Contracts\Container\Container;
use LogicException;

final class InviteHandlers
{
    /** @var array<string, class-string<InviteHandler>> */
    private array $handlers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<InviteHandler>  $handler
     */
    public function register(Role $role, string $handler): void
    {
        $this->handlers[$role->value] = $handler;
    }

    public function for(Role $role): InviteHandler
    {
        $class = $this->handlers[$role->value]
            ?? throw new LogicException("No invite handler is registered for role [{$role->value}].");

        return $this->container->make($class);
    }
}

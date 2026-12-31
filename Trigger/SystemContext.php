<?php

namespace Kanboard\Plugin\Deed\Trigger;

use Closure;
use Kanboard\Core\User\UserSession;
use Pimple\Container;

/**
 * Runs background work as Kanboard itself, as `./cli` does. A page visit can start that work, but it is not the
 * visitor's: a task it creates is not theirs, and it may be in a project they cannot see.
 */
final class SystemContext
{
    public function __construct(private readonly Container $container)
    {
    }

    public function run(Closure $work): mixed
    {
        $visitor = $this->container['userSession'];
        if (!$visitor->isLogged()) {
            return $work();
        }

        // Swapped, not signed out: the stored session stays as it is, whatever happens during the work.
        $this->become(new class($this->container) extends UserSession {
            public function isLogged()
            {
                return false;
            }

            public function getAll()
            {
                return [];
            }
        });
        try {
            return $work();
        } finally {
            $this->become($visitor);
        }
    }

    /** Core attaches the automatic actions of the projects this session can see, and of every project for nobody. */
    private function become(UserSession $session): void
    {
        unset($this->container['userSession']);
        $this->container['userSession'] = $session;
        $this->container['actionManager']->removeEvents();
        $this->container['actionManager']->attachEvents();
    }
}

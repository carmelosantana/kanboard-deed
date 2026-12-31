<?php

namespace Kanboard\Plugin\Deed\Trigger;

use Closure;
use Kanboard\Action\Base as Action;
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

        // Core attaches the automatic actions of the projects this session can see, and of every project for nobody.
        $visitorsActions = $this->attachedActions();
        try {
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
            $this->replaceActions([]);
            $this->container['actionManager']->attachEvents();

            return $work();
        } finally {
            // Nothing here may need the database: it can be what failed.
            $this->become($visitor);
            $this->replaceActions($visitorsActions);
        }
    }

    private function become(UserSession $session): void
    {
        unset($this->container['userSession']);
        $this->container['userSession'] = $session;
    }

    /** @return list<array{string, array{Action, string}}> Event names with their automatic actions. */
    private function attachedActions(): array
    {
        $attached = [];
        foreach ($this->container['dispatcher']->getListeners() as $event => $listeners) {
            foreach ($listeners as $listener) {
                if (is_array($listener) && $listener[0] instanceof Action) {
                    $attached[] = [$event, $listener];
                }
            }
        }

        return $attached;
    }

    private function replaceActions(array $actions): void
    {
        foreach ($this->attachedActions() as [$event, $listener]) {
            $this->container['dispatcher']->removeListener($event, $listener);
        }
        foreach ($actions as [$event, $listener]) {
            $this->container['dispatcher']->addListener($event, $listener);
        }
    }
}

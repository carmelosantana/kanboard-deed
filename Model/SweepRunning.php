<?php

namespace Kanboard\Plugin\Deed\Model;

use RuntimeException;

/** Another process is refreshing the due domains right now. */
final class SweepRunning extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another refresh is still running');
    }
}

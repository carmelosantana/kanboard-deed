<?php

namespace Kanboard\Plugin\Deed\Model;

use LengthException;

/** A bulk add over DomainModel::MAX_BULK_BYTES ('input_too_large') or MAX_BULK_ENTRIES ('too_many_domains'). */
class BulkLimitException extends LengthException
{
    /** The reason shown on the Bulk add page and returned as the API error's data. */
    public function reason(): string
    {
        return $this->getMessage() === 'input_too_large'
            ? t('Domain input is limited to %d KB.', intdiv(DomainModel::MAX_BULK_BYTES, 1024))
            : t('Add at most %d domains at a time.', DomainModel::MAX_BULK_ENTRIES);
    }
}

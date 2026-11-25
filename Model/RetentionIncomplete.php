<?php
namespace Kanboard\Plugin\Lifeboat\Model;

/**
 * Retention deleted what it could but left archives behind (a file it could not remove). Thrown after the whole
 * pass, so one undeletable archive never stops the rest; $deleted and $failed are archive row ids. The message
 * names no path; the first failure is the previous exception.
 */
final class RetentionIncomplete extends \RuntimeException
{
    /**
     * @param int[] $deleted
     * @param int[] $failed
     */
    public function __construct(public readonly array $deleted, public readonly array $failed, ?\Throwable $previous = null)
    {
        parent::__construct('Retention could not delete every archive', 0, $previous);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Lang;

use Exception;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Throwable;

final class ExceptionInfo extends Exception
{
    /** @var PersistentMapInterface<mixed, mixed> */
    private readonly PersistentMapInterface $data;

    /**
     * PHP keeps an exception message as a string, so a nil message is
     * remembered here for `ex-message` to answer nil, as Clojure does.
     */
    private readonly bool $hasMessage;

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $data
     */
    public function __construct(
        ?string $message,
        ?PersistentMapInterface $data,
        ?Throwable $cause = null,
    ) {
        parent::__construct($message ?? '', 0, $cause);
        $this->hasMessage = $message !== null;
        $this->data = $data ?? TypeFactory::getInstance()->persistentMapFromKVs();
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>
     */
    public function getData(): PersistentMapInterface
    {
        return $this->data;
    }

    public function getMessageOrNull(): ?string
    {
        return $this->hasMessage ? $this->getMessage() : null;
    }
}

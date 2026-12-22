<?php

declare(strict_types=1);

namespace OCA\Opds\Listener;

use OCA\Opds\Service\Notes;
use OCA\Opds\Service\Shelves;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Removes the shelves of a deleted user, and with them their links, and the notes read from Calibre.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
    public function __construct(
        private Shelves $shelves,
        private Notes $notes,
    ) {
    }

    public function handle(Event $event): void {
        if ($event instanceof UserDeletedEvent) {
            $this->shelves->deleteAll($event->getUser()->getUID());
            $this->notes->deleteAll($event->getUser()->getUID());
        }
    }
}

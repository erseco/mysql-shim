<?php

declare(strict_types=1);

namespace BridgeObserver;

use Laminas\Mvc\MvcEvent;
use Omeka\Module\AbstractModule;

// Test fixture for disposable browser sites. It only observes: the database,
// the driver and the SQL of Omeka and of its modules are left as they are.
class Module extends AbstractModule
{
    public function onBootstrap(MvcEvent $event): void
    {
        parent::onBootstrap($event);
        $services = $this->getServiceLocator();
        Recorder::attach($services->get('Omeka\Connection'), $services->get('Omeka\Logger'));
        $events = $event->getApplication()->getEventManager();
        $events->attach(MvcEvent::EVENT_DISPATCH_ERROR, [Recorder::class, 'mvcError'], 1000);
        $events->attach(MvcEvent::EVENT_RENDER_ERROR, [Recorder::class, 'mvcError'], 1000);
    }
}

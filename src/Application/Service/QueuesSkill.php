<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;

/**
 * The Queues UI-skill: the queues' throughput, failures, wait and run time,
 * what is waiting and what was dead-lettered, as `queue:stats` and
 * `queue:failed` show them in a terminal. Identity + entry only; the body is
 * rendered by `/os/app/queues`.
 */
#[AsApp(
    name: 'Queues',
    title: 'Queues',
    entry: '/os/app/queues',
    icon: 'list',
    summary: 'Open Queues to see how background jobs are doing — throughput, failures, waiting and dead-lettered jobs.',
    useWhen: 'The user asks about queues, background jobs, failed or stuck jobs, or the queue dashboard.',
    // The queues hold every tenant's jobs; the handler refuses a tenant admin
    // too, this only keeps the icon out of their launcher.
    operatorOnly: true,
)]
final class QueuesSkill
{
}

<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Contract;

/**
 * A console surface for the site's staff only: an owner or an admin opens it,
 * an editor and a member do not.
 *
 * It changes nothing at the gate (a surface with no marker is closed to
 * members too). It says the closure is a decision: every console surface
 * declares who it is for, staff ({@see OsStaffSurfaceInterface},
 * {@see OsContentSurfaceInterface}, {@see OsOperatorSurfaceInterface}) or
 * members ({@see OsMemberSurfaceInterface}), and a test refuses a route that
 * declares neither.
 */
interface OsStaffSurfaceInterface extends OsSurfacePayloadInterface
{
}

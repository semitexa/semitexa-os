<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Contract;

/**
 * A console surface a member opens: a signed-in person of the site who is not
 * on its staff ({@see \Semitexa\Platform\User\Domain\Enum\UserRole::Member}).
 *
 * Members are people the operator has never met, so the rule fails CLOSED: a
 * member opens a surface only when its payload carries this marker, and a
 * route added tomorrow without it is closed to them. A surface that also
 * carries {@see OsOperatorSurfaceInterface} never opens for a member, whatever
 * else it says.
 *
 * Only surfaces that show a person nothing but their own data may carry it:
 * one that reads or writes the site's shared state would hand a stranger the
 * staff's workspace. What the site publishes to everyone is not that workspace:
 * the look its staff shared (colours only, GET /os/skin) may be read by a member.
 *
 * The staff roles are unaffected: an owner, an admin and an editor open what
 * they opened before.
 */
interface OsMemberSurfaceInterface extends OsSurfacePayloadInterface
{
}

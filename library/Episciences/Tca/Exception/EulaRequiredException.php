<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * 451: Turnitin requires the acceptance of its EULA.
 *
 * Not expected: the Crossref Similarity Check agreement waives the EULA (tenant.require_eula is false).
 * Handled defensively on every endpoint as a final error, never retried (spec §4.7, certification question 5).
 */
final class EulaRequiredException extends RequestRejectedException
{
}

<?php

declare(strict_types=1);

namespace Episciences\Api;

use RuntimeException;

/**
 * The bibliographic reference API gave no usable answer: the references of the paper are unknown,
 * which does not mean that it has none.
 */
final class BiblioRefUnavailableException extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Origin of a dashboard paper lookup request.
 */
enum PaperLookupOrigin: string
{
    case MANAGE = '';
    case ASSIGNED_ARTICLES = 'assigned_articles';
    case MY_SUBMISSIONS = 'my_submissions';
}

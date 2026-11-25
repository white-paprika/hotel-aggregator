<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

enum WriteOutcome
{
    case Succeeded;
    case Terminal;
}

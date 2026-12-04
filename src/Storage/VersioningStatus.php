<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

enum VersioningStatus: string
{
    case Unversioned = 'Unversioned';
    case Enabled = 'Enabled';
    case Suspended = 'Suspended';
}

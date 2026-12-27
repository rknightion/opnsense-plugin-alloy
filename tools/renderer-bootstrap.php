<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

function loadAlloyRenderer(string $library): void
{
    require_once "$library/ValidationError.php";
    require_once "$library/Catalogue.php";
    require_once "$library/Fragments.php";
    require_once "$library/Renderer.php";
}

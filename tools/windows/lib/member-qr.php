<?php

declare(strict_types=1);

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

require $argv[1];

echo new Writer(new ImageRenderer(new RendererStyle(240), new SvgImageBackEnd()))->writeString($argv[2]);

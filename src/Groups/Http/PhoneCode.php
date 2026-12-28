<?php

declare(strict_types=1);

namespace App\Groups\Http;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\Writer\SvgWriter;

/** A group's code as the drawer and the tablet show it */
final class PhoneCode
{
    /**
     * @param array{name:string,url:string|null,working:bool} $code
     *
     * @return array{name:string,url:string|null,working:bool,qr:string|null}
     */
    public static function of(array $code): array {
        return [
            ...$code,
            'qr' => $code['url'] === null
                ? null
                : new Builder(writer: new SvgWriter(), data: $code['url'], encoding: new Encoding('UTF-8'), size: 600)
                    ->build()->getString(),
        ];
    }
}

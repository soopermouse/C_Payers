<?php
declare(strict_types=1);
namespace App\CPayers\Application;
final class PayerException extends \RuntimeException {
    public function __construct(public readonly int $status,string $code){parent::__construct($code);}
}

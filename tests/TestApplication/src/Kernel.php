<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use RemoteMessenger\RemoteMessengerBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new RemoteMessengerBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }
}

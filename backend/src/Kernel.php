<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * Purpose: Symfony's application class. MicroKernelTrait supplies the setup from config/.
 */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;
}

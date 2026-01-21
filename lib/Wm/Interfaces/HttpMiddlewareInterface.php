<?php
namespace Wm\Interfaces;

use Wm\Http\Middleware;

interface HttpMiddlewareInterface {
	public function middleware(Middleware $middleware);
}

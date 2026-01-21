<?php
namespace Wm\Interfaces;

interface ExceptionHandlerInterface {
	public function register(): void;
	public function unregister(): void;
}

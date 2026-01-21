<?php
namespace Wm\Interfaces;

interface LoggerInterface {
	public function __construct(array $setting);
	public function write(string $message);
	public function plain(string $log);
	public function __invoke(string $message);
}

<?php
namespace Wm\Interfaces;

interface DebuggerInterface {
	public function dump(mixed ...$vars): self;
	public function __invoke(mixed ...$vars): self;
}

<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCP\IMemcache;

/**
 * In-memory IMemcache for unit tests: what the guard needs to count deletions and to
 * deduplicate work (add() is atomic in Redis and APCu). TTLs are ignored.
 *
 * Parameters are untyped on purpose: IMemcache's signatures differ slightly between
 * Nextcloud 33 and 35, and an untyped parameter is compatible with both.
 */
class ArrayMemcache extends ArrayCache implements IMemcache {

	public function add($key, $value, $ttl = 0) {
		if ($this->hasKey($key)) {
			return false;
		}
		return $this->set($key, $value, $ttl);
	}

	public function inc($key, $step = 1) {
		$value = (int)$this->get($key) + $step;
		$this->set($key, $value);
		return $value;
	}

	public function dec($key, $step = 1) {
		$value = (int)$this->get($key) - $step;
		$this->set($key, $value);
		return $value;
	}

	public function cas($key, $old, $new) {
		if ($this->get($key) !== $old) {
			return false;
		}
		return $this->set($key, $new);
	}

	public function cad($key, $old) {
		if ($this->get($key) !== $old) {
			return false;
		}
		return $this->remove($key);
	}

	public function ncad($key, $old): bool {
		if (!$this->hasKey($key) || $this->get($key) === $old) {
			return false;
		}
		return $this->remove($key);
	}
}

<?php

declare(strict_types=1);

namespace Art\Updater;

final readonly class Snapshot {

	/**
	 * @param array<string, array<string, mixed>> $plugins
	 * @param array<string, string>               $assets
	 */
	public function __construct(
		private array $plugins,
		private ?string $release = null,
		private ?string $generated_at = null,
		private array $assets = [],
	) {
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function get_plugins(): array {
		return $this->plugins;
	}

	public function has_plugin( string $slug ): bool {
		return isset( $this->plugins[ $slug ] ) && is_array( $this->plugins[ $slug ] );
	}

	public function get_version( string $slug ): ?string {
		if ( ! $this->has_plugin( $slug ) ) {
			return null;
		}

		$version = $this->plugins[ $slug ]['version'] ?? null;

		return is_string( $version ) && '' !== $version ? $version : null;
	}

	/**
	 * URL ZIP-ассета плагина из релиза (для установки недостающего пакета).
	 */
	public function get_package_url( string $slug ): ?string {
		if ( ! $this->has_plugin( $slug ) ) {
			return null;
		}

		$package = $this->plugins[ $slug ]['package'] ?? null;

		if ( ! is_string( $package ) || '' === $package ) {
			return null;
		}

		$url = $this->assets[ $package ] ?? null;

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	public function get_release(): ?string {
		return $this->release;
	}

	public function get_generated_at(): ?string {
		return $this->generated_at;
	}
}

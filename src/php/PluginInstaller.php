<?php

declare(strict_types=1);

namespace Art\Updater;

/**
 * Установка недостающего плагина по slug из GitHub-релиза (ADR-0016 Phase 0).
 *
 * Контракт `get_update()` не меняется: он остаётся про обновление
 * *установленных* плагинов. Установка идёт из того же релиза
 * (`update-metadata.json` + ZIP-ассеты), URL пакета — только из metadata,
 * скачивание — с `AUP_GITHUB_TOKEN` (приватный релиз) через
 * `upgrader_pre_download` (Plugin_Upgrader сам по себе авторизацию не умеет).
 *
 * Результат — массив с `success`/`error_code` (коды `aup_*`), не исключения:
 * вызывающий сервис строит человекочитаемую причину и аудит.
 */
final class PluginInstaller {

	private ?GitHubProvider $provider;

	public function __construct( ?GitHubProvider $provider = null ) {

		$this->provider = $provider ?? GitHubProvider::from_site();
	}


	/**
	 * Плагин установлен? Возвращает plugin_file (slug/slug.php) или null.
	 */
	public function is_installed( string $slug ): ?string {

		$installed = $this->installed_plugins();

		foreach ( array_keys( $installed ) as $plugin_file ) {
			if ( str_starts_with( $plugin_file, $slug . '/' ) || $plugin_file === $slug . '.php' ) {
				return $plugin_file;
			}
		}

		return null;
	}


	/**
	 * Скачивание ZIP-ассета релиза в tmp-файл (Authorization из AUP_GITHUB_TOKEN).
	 * Публичный хелпер для внешних upgrader-сценариев (например, «Обновить»
	 * на странице «Состав контура»): tmp-файл удаляет вызывающий.
	 *
	 * @return string|\WP_Error Путь к tmp-файлу или ошибка.
	 */
	public function download( string $package_url ): string|\WP_Error {

		return $this->download_package( $package_url );
	}


	/**
	 * Обновление установленного плагина по slug из релиза.
	 *
	 * Plugin_Upgrader::upgrade() берёт пакет из транзиента update_plugins:
	 * если ответа там нет (CLI / отключённая проверка обновлений), он
	 * добавляется из snapshot — формат идентичен inject_update() у
	 * PluginUpdater. Авторизация скачивания — через upgrader_pre_download
	 * (свой downloader, как в install()).
	 *
	 * @return array{success: bool, error_code: string, message: string, version: string|null}
	 */
	public function update( string $slug ): array {

		$slug = strtolower( trim( $slug ) );

		$plugin_file = $this->is_installed( $slug );

		if ( null === $plugin_file ) {
			return $this->error( Config::ERROR_NOT_FOUND, sprintf( 'Plugin "%s" is not installed.', $slug ) );
		}

		if ( null === $this->provider ) {
			return $this->error(
				Config::ERROR_NO_PROVIDER,
				'GitHub provider is not configured (check AUP_GITHUB_REPOSITORY / AUP_GITHUB_PRIVATE / AUP_GITHUB_TOKEN).'
			);
		}

		$snapshot = $this->provider->get_snapshot();

		if ( null === $snapshot ) {
			return $this->error( Config::ERROR_METADATA, 'Release metadata is not available.' );
		}

		$remote_version = $snapshot->get_version( $slug );
		$package_url    = $snapshot->get_package_url( $slug );

		if ( null === $remote_version || null === $package_url ) {
			return $this->error( Config::ERROR_NOT_IN_RELEASE, sprintf( 'Plugin "%s" is missing from the release metadata.', $slug ) );
		}

		$installed_plugins = $this->installed_plugins();
		$local_version     = (string) ( $installed_plugins[ $plugin_file ]['Version'] ?? '' );

		if ( '' !== $local_version && ! version_compare( $remote_version, $local_version, '>' ) ) {
			return [
				'success'     => false,
				'error_code'  => Config::ERROR_UP_TO_DATE,
				'message'     => sprintf( 'Plugin "%s" is up to date (%s).', $slug, $local_version ),
				'version'     => $local_version,
			];
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		WP_Filesystem();

		$this->ensure_transient_response( $plugin_file, $slug, $remote_version, $package_url );

		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );

		$tmp_file = null;

		$pre_download = function ( $reply, $package ) use ( $package_url, &$tmp_file ) {
			if ( false !== $reply || ! is_string( $package ) || $package !== $package_url ) {
				return $reply;
			}

			$tmp_file = $this->download_package( $package );

			return $tmp_file;
		};

		add_filter( 'upgrader_pre_download', $pre_download, 10, 2 );

		try {
			$result = $upgrader->upgrade( $plugin_file );
		} finally {
			remove_filter( 'upgrader_pre_download', $pre_download, 10 );
		}

		if ( is_string( $tmp_file ) && '' !== $tmp_file ) {
			wp_delete_file( $tmp_file );
		}

		if ( is_wp_error( $result ) ) {
			return $this->error( $result->get_error_code(), $result->get_error_message() );
		}

		if ( ! is_array( $result ) ) {
			return $this->error( Config::ERROR_INSTALL, 'Plugin upgrade failed.' );
		}

		return [
			'success'     => true,
			'error_code'  => '',
			'message'     => sprintf( 'Plugin "%s" updated to %s.', $slug, $remote_version ),
			'version'     => $remote_version,
		];
	}


	/**
	 * Гарантия ответа в транзиенте update_plugins для plugin_file
	 * (Plugin_Upgrader::upgrade() без него вернёт up-to-date).
	 */
	private function ensure_transient_response( string $plugin_file, string $slug, string $version, string $package_url ): void {

		$current = get_site_transient( 'update_plugins' );

		if ( is_object( $current ) && isset( $current->response[ $plugin_file ] ) ) {
			return;
		}

		$item = (object) [
			'id'           => $plugin_file,
			'slug'         => $slug,
			'plugin'       => $plugin_file,
			'new_version'  => $version,
			'url'          => '',
			'package'      => $package_url,
			'requires'     => '',
			'tested'       => '',
			'requires_php' => '',
		];

		if ( ! is_object( $current ) ) {
			$current = (object) [
				'last_checked'    => time(),
				'version_checked' => (string) get_bloginfo( 'version' ),
				'updates'         => [],
				'response'        => [],
				'translations'    => [],
			];
		}

		if ( ! isset( $current->response ) || ! is_array( $current->response ) ) {
			$current->response = [];
		}

		$current->response[ $plugin_file ] = $item;

		set_site_transient( 'update_plugins', $current );
	}


	/**
	 * Установка недостающего плагина по slug.
	 *
	 * @return array{success: bool, error_code: string, message: string, plugin_file: string|null, version: string|null}
	 */
	public function install( string $slug ): array {

		$slug = strtolower( trim( $slug ) );

		if ( 1 !== preg_match( '/^[a-z0-9_-]+$/', $slug ) ) {
			return $this->error( Config::ERROR_INSTALL, 'Invalid plugin slug: ' . $slug );
		}

		if ( null === $this->provider ) {
			return $this->error(
				Config::ERROR_NO_PROVIDER,
				'GitHub provider is not configured (check AUP_GITHUB_REPOSITORY / AUP_GITHUB_PRIVATE / AUP_GITHUB_TOKEN).'
			);
		}

		$snapshot = $this->provider->get_snapshot();

		if ( null === $snapshot ) {
			return $this->error( Config::ERROR_METADATA, 'Release metadata is not available.' );
		}

		$package_url = $snapshot->get_package_url( $slug );

		if ( null === $package_url ) {
			return $this->error( Config::ERROR_NOT_IN_RELEASE, sprintf( 'Plugin "%s" is missing from the release metadata.', $slug ) );
		}

		$existing = $this->is_installed( $slug );

		if ( null !== $existing ) {
			return [
				'success'     => false,
				'error_code'  => Config::ERROR_ALREADY_PRESENT,
				'message'     => sprintf( 'Plugin "%s" is already installed.', $slug ),
				'plugin_file' => $existing,
				'version'     => $snapshot->get_version( $slug ),
			];
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		WP_Filesystem();

		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );

		$tmp_file = null;

		// Plugin_Upgrader сам по себе авторизацию не умеет: download_url() не
		// отправит Authorization. Фильтр upgrader_pre_download возвращает
		// заранее скачанный tmp-файл — апгрейдер использует его как пакет.
		$pre_download = function ( $reply, $package ) use ( $package_url, &$tmp_file ) {
			if ( false !== $reply || ! is_string( $package ) || $package !== $package_url ) {
				return $reply;
			}

			$tmp_file = $this->download_package( $package );

			return $tmp_file;
		};

		add_filter( 'upgrader_pre_download', $pre_download, 10, 2 );

		try {
			$result = $upgrader->install( $package_url );
		} finally {
			remove_filter( 'upgrader_pre_download', $pre_download, 10 );
		}

		if ( is_string( $tmp_file ) && '' !== $tmp_file ) {
			wp_delete_file( $tmp_file );
		}

		if ( is_wp_error( $result ) ) {
			return $this->error( $result->get_error_code(), $result->get_error_message() );
		}

		if ( ! is_array( $result ) || empty( $result['destination'] ) ) {
			return $this->error( Config::ERROR_INSTALL, 'Plugin installation failed (no destination directory).' );
		}

		$this->normalize_destination( $slug, (string) $result['destination'] );

		$plugin_file = $this->is_installed( $slug );

		if ( null === $plugin_file ) {
			return $this->error( Config::ERROR_INSTALL, 'Plugin directory was created, but the main plugin file was not found.' );
		}

		return [
			'success'     => true,
			'error_code'  => '',
			'message'     => sprintf( 'Plugin "%s" installed.', $slug ),
			'plugin_file' => $plugin_file,
			'version'     => $snapshot->get_version( $slug ),
		];
	}


	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function installed_plugins(): array {

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		return (array) get_plugins();
	}


	private function error( string $code, string $message ): array {

		return [
			'success'     => false,
			'error_code'  => '' !== $code ? $code : Config::ERROR_INSTALL,
			'message'     => $message,
			'plugin_file' => null,
			'version'     => null,
		];
	}


	/**
	 * ZIP релиза распаковывается в каталог с именем из архива; нормализуем
	 * destination к слагу плагина (как PluginUpdater::after_install при обновлении).
	 */
	private function normalize_destination( string $slug, string $destination ): void {

		$from = untrailingslashit( $destination );
		$to   = untrailingslashit( WP_PLUGIN_DIR . '/' . $slug );

		if ( '' === $from || $from === $to ) {
			return;
		}

		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) || $wp_filesystem->exists( $to ) ) {
			return;
		}

		$wp_filesystem->move( $from, $to );
	}


	/**
	 * Скачивание ZIP-ассета: дублирует логику PluginUpdater (приватную) —
	 * общий downloader не выносился, чтобы не трогать выпущенный контракт;
	 * при следующей доработке updater вынести в общий класс.
	 */
	private function download_package( string $url ): string|\WP_Error {

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$tmp = wp_tempnam( $url );

		if ( ! $tmp ) {
			return new \WP_Error( Config::ERROR_TMP, 'Could not create a temporary file for the plugin package.' );
		}

		$response = $this->request_package( $url, $tmp );

		if ( is_wp_error( $response ) ) {
			wp_delete_file( $tmp );

			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( in_array( $code, [ 301, 302, 303, 307, 308 ], true ) ) {
			$location = wp_remote_retrieve_header( $response, 'location' );

			if ( ! is_string( $location ) || '' === $location ) {
				wp_delete_file( $tmp );

				return new \WP_Error( Config::ERROR_REDIRECT, 'GitHub asset redirect is missing a Location header.' );
			}

			$response = $this->request_package( $location, $tmp, false );
		}

		if ( is_wp_error( $response ) ) {
			wp_delete_file( $tmp );

			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			wp_delete_file( $tmp );

			return new \WP_Error( Config::ERROR_DOWNLOAD, 'GitHub asset download failed.' );
		}

		return $tmp;
	}


	private function request_package( string $url, string $filename, bool $authorize = true ): array|\WP_Error {

		$headers = [
			'User-Agent' => 'art-updater',
		];

		if ( $authorize && $this->is_github_asset_url( $url ) ) {
			$headers['Accept'] = 'application/octet-stream';
			$token             = Config::constant_string( Config::GITHUB_TOKEN );

			if ( '' !== $token ) {
				$headers['Authorization'] = 'Bearer ' . $token;
			}
		}

		return wp_remote_get(
			$url,
			[
				'timeout'     => 300,
				'redirection' => 0,
				'headers'     => $headers,
				'stream'      => true,
				'filename'    => $filename,
			]
		);
	}


	private function is_github_asset_url( string $url ): bool {

		$host = wp_parse_url( $url, PHP_URL_HOST );
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return 'api.github.com' === $host
			&& is_string( $path )
			&& str_contains( $path, '/releases/assets/' );
	}
}

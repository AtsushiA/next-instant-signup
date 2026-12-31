<?php
/**
 * Plugin Name: NExT-Instant Signup
 * Plugin URI: https://next-season.net
 * Description: ワークショップ参加者が確認メールなしで即時登録でき、ログイン情報をログインページに表示する WordPress Multisite 用 mu-plugin。
 * Version: 1.0.2
 * Author: NExT-Season
 * Author URI: https://next-season.net
 * License: GPL v2 or later
 * Text Domain: next-instant-signup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ブロックテーマ（unitone）には header.php / footer.php がないため、
// wp-signup.php の get_header()/get_footer() が出す非推奨通知を抑制する。
add_filter(
	'deprecated_file_trigger_error',
	function ( $trigger ) {
		$php_self = sanitize_text_field( wp_unslash( $_SERVER['PHP_SELF'] ?? '' ) );
		if ( str_ends_with( $php_self, 'wp-signup.php' ) ) {
			return false;
		}
		return $trigger;
	}
);

// 確認メールを止める（ユーザー登録・ブログ登録どちらも）
add_filter( 'wpmu_signup_user_notification', '__return_false' );
add_filter( 'wpmu_signup_blog_notification', '__return_false' );

// ユーザー登録後にユーザー名でサブサイトを作成する。
// ブログ登録フロー（nextis_blog_signup_active が true）では
// wpmu_activate_signup() がサイトを作るためスキップ。
add_action( 'user_register', function ( $user_id ) {

	if ( ! empty( $GLOBALS['nextis_blog_signup_active'] ) ) {
		return;
	}

	$blogs = get_blogs_of_user( $user_id );
	if ( count( $blogs ) > 1 ) {
		return;
	}

	$user     = get_userdata( $user_id );
	$username = $user->user_login;

	$slug = preg_replace( '/[^a-z0-9-]/', '', strtolower( $username ) );

	if ( empty( $slug ) ) {
		return;
	}

	// 予約済みパス（blog, feed, page, embed, wp-admin 等）や禁止名でサイトを作ると、
	// メインサイトの URL（/blog/ 配下の投稿や /feed/ など）を乗っ取れてしまうため除外する。
	// wpmu_create_blog() 自体はこれらを検証しない。
	$reserved = array_merge(
		get_subdirectory_reserved_names(),
		(array) get_site_option( 'illegal_names', array() )
	);
	if ( in_array( $slug, array_map( 'strtolower', $reserved ), true ) ) {
		return;
	}

	if ( get_id_from_blogname( $slug ) ) {
		return;
	}

	$site_id = wpmu_create_blog(
		DOMAIN_CURRENT_SITE,
		'/' . $slug . '/',
		$username . 'のサイト',
		$user_id,
		array(
			'public'  => 0,
			'lang_id' => 0,
		),
		get_current_network_id()
	);

	if ( is_wp_error( $site_id ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( 'NExT-Instant Signup: Site Create Error: ' . $site_id->get_error_message() );
		return;
	}

	add_user_to_blog( $site_id, $user_id, 'administrator' );
} );

/**
 * Buffer wp-signup.php output so a server-side redirect is always possible.
 *
 * When output_buffering=0, headers are sent as soon as get_header() runs.
 * Starting a buffer at before_signup_header (before get_header) keeps headers
 * unsent until nextis_do_redirect() discards the buffer and issues a Location header.
 */
add_action(
	'before_signup_header',
	function () {
		ob_start();
	},
	0
);

/**
 * Discard any output buffer and issue a server-side redirect.
 *
 * @param string $url Redirect destination URL.
 */
function nextis_do_redirect( $url ) {
	if ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	wp_safe_redirect( $url );
	exit;
}

/**
 * Activate signup immediately, store credentials, and redirect.
 *
 * @param string $key  Activation key.
 * @param string $user Username.
 */
function nextis_activate_and_store_creds( $key, $user ) {
	$result = wpmu_activate_signup( $key );

	if ( is_wp_error( $result ) ) {
		// ユーザーがすでに存在する場合（前回テストの残骸）はログインページへ誘導する.
		if ( username_exists( $user ) ) {
			$url = wp_login_url() . '?nextis_already_exists=1&nextis_user=' . rawurlencode( $user );
			nextis_do_redirect( $url );
		}
		return;
	}

	// wpmu_activate_signup() はユーザーを自動ログインさせるため、
	// 認証情報を表示するために明示的にログアウトさせる。
	wp_clear_auth_cookie();
	wp_set_current_user( 0 );

	$token         = wp_generate_password( 32, false );
	$transient_key = 'nextis_creds_' . $token;

	// wpmu_create_blog() may leave wp_installing() as true, causing set_site_transient()
	// to skip the DB write and store only in the object cache.
	// Temporarily reset it so the transient is persisted to wp_sitemeta.
	$was_installing = wp_installing();
	if ( $was_installing ) {
		wp_installing( false );
	}

	set_site_transient(
		$transient_key,
		array(
			'user_login' => $user,
			'password'   => $result['password'],
		),
		10 * MINUTE_IN_SECONDS
	);

	if ( $was_installing ) {
		wp_installing( true );
	}

	// wp_login_url() はログイン済みユーザーの場合にダッシュボードへリダイレクトする可能性があるため、
	// 直接 wp-login.php へリダイレクトする.
	$url = network_site_url( 'wp-login.php', 'login' ) . '?nextis_registered=' . rawurlencode( $token );
	nextis_do_redirect( $url );
}

// ユーザー単体登録フロー: 即時アクティベート
add_action(
	'after_signup_user',
	function ( $user, $user_email, $key ) {
		nextis_activate_and_store_creds( $key, $user );
	},
	10,
	3
);

// サイト登録フロー: 即時アクティベート。
// nextis_blog_signup_active フラグで user_register での重複サイト作成を防ぐ。
// after_signup_blog は WordPress 4.4 で after_signup_site に改名された.
add_action(
	'after_signup_site',
	function ( $_domain, $_path, $_title, $user, $_email, $key ) {
		$GLOBALS['nextis_blog_signup_active'] = true;
		nextis_activate_and_store_creds( $key, $user );
		$GLOBALS['nextis_blog_signup_active'] = false;
	},
	10,
	6
);

// ログインページで認証情報を表示する。
add_filter(
	'login_message',
	function ( $message ) {

		// ユーザーがすでに存在していた場合のメッセージ。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示のみ、操作なし。
		if ( ! empty( $_GET['nextis_already_exists'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示用途のみ。
			$existing_user = sanitize_text_field( wp_unslash( $_GET['nextis_user'] ?? '' ) );
			$message      .= '<div class="message" style="padding: 12px 16px; border-left: 4px solid #d63638;">';
			$message      .= '<p style="margin:0 0 8px;"><strong>このユーザー名はすでに登録済みです。</strong></p>';
			if ( $existing_user ) {
				$message .= '<p style="margin:0 0 4px;">ユーザー名：<code style="background:#f0f0f1;padding:2px 6px;">' . esc_html( $existing_user ) . '</code></p>';
			}
			$message .= '<p style="margin:0;">以前に設定したパスワードでログインするか、「パスワードをお忘れですか？」からリセットしてください。</p>';
			$message .= '</div>';
			return $message;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- トランジェントで検証済み。
		if ( empty( $_GET['nextis_registered'] ) ) {
			return $message;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- トランジェントで検証済み。
		$token = sanitize_text_field( wp_unslash( $_GET['nextis_registered'] ) );
		$creds = get_site_transient( 'nextis_creds_' . $token );

		if ( ! $creds ) {
			return $message;
		}

		// 一度表示したら削除.
		delete_site_transient( 'nextis_creds_' . $token );

		$message .= '<div class="message" style="padding: 12px 16px; border-left: 4px solid #00a32a;">';
		$message .= '<p style="margin:0 0 8px;"><strong>登録が完了しました！</strong></p>';
		$message .= '<p style="margin:0 0 4px;">以下の情報でログインしてください。</p>';
		$message .= '<p style="margin:0 0 4px;">ユーザー名：<code style="background:#f0f0f1;padding:2px 6px;">' . esc_html( $creds['user_login'] ) . '</code></p>';
		$message .= '<p style="margin:0;">パスワード：<code style="background:#f0f0f1;padding:2px 6px;">' . esc_html( $creds['password'] ) . '</code></p>';
		$message .= '</div>';

		return $message;
	}
);

// wp_loaded アクションで、nextis_registered パラメータがある場合に明示的にログアウトし、再リダイレクトする。
add_action(
	'wp_loaded',
	function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- トランジェントで検証済み。
		if ( empty( $_GET['nextis_registered'] ) ) {
			return;
		}

		// 既にログイン済みの場合にのみ処理する（ログアウトのため）
		if ( ! is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- トランジェントで検証済み。
		$token = sanitize_text_field( wp_unslash( $_GET['nextis_registered'] ) );
		$creds = get_site_transient( 'nextis_creds_' . $token );

		if ( ! $creds ) {
			return;
		}

		// 明示的にログアウト
		wp_logout();

		// 再リダイレクト（メッセージを表示するため）
		$url = network_site_url( 'wp-login.php', 'login' ) . '?nextis_registered=' . rawurlencode( $token );
		wp_safe_redirect( $url );
		exit;
	}
);

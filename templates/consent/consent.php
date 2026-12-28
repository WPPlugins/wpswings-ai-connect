<?php
/**
 * Consent screen: a standalone page, admin styles off.
 *
 * @package WPSwings\AIConnect
 *
 * @var array<string, mixed> $view Data from ConsentPage::view().
 */

defined( 'ABSPATH' ) || exit;

$wps_ai_rows = array(
	'wps.read'      => array(
		'letter' => 'R',
		'title'  => __( 'Read your site', 'wpswings-ai-connect' ),
		'detail' => __( 'Posts, pages, media, comments, users, plugins, themes and settings.', 'wpswings-ai-connect' ),
	),
	'wps.write'     => array(
		'letter' => 'W',
		'title'  => __( 'Create and edit content', 'wpswings-ai-connect' ),
		'detail' => __( 'Every call is logged.', 'wpswings-ai-connect' ),
	),
	'wps.admin'     => array(
		'letter' => 'A',
		'title'  => __( 'See user email addresses', 'wpswings-ai-connect' ),
		'detail' => '',
	),
	'wps.customers' => array(
		'letter' => 'C',
		'title'  => __( 'See customer details in orders', 'wpswings-ai-connect' ),
		'detail' => __( 'Names, email addresses, phone numbers and addresses of your customers, their notes at checkout and order notes.', 'wpswings-ai-connect' ),
	),
);
// What wps.admin can change depends on the tools installed (ConsentPage::admin_changes()).
$wps_ai_admin_does = isset( $view['admin_does'] ) ? array_map( 'strval', (array) $view['admin_does'] ) : array();
if ( $wps_ai_admin_does ) {
	$wps_ai_rows['wps.admin']['title']  = __( 'Manage menus', 'wpswings-ai-connect' );
	$wps_ai_rows['wps.admin']['detail'] = sprintf(
		/* translators: %s: list of what the AI app may change, such as "create and change navigation menus". */
		__( 'It can %s. Menu links to web addresses wait for your approval. Also shows user email addresses.', 'wpswings-ai-connect' ),
		wp_sprintf_l( '%l', $wps_ai_admin_does )
	);
}
// What the user's role lets the app read (ConsentPage::reads()); the fixed text is the fallback.
$wps_ai_reads = isset( $view['reads'] ) ? array_map( 'strval', (array) $view['reads'] ) : array();
if ( $wps_ai_reads ) {
	$wps_ai_rows['wps.read']['detail'] = sprintf(
		/* translators: %s: list of what the AI app may read, such as "posts and pages, comments and users". */
		__( 'Includes %s.', 'wpswings-ai-connect' ),
		wp_sprintf_l( '%l', $wps_ai_reads )
	);
}
$wps_ai_scopes = isset( $view['scopes'] ) ? (array) $view['scopes'] : array();
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>
<?php
/* translators: %s: site name. */
echo esc_html( sprintf( __( 'Approve access · %s', 'wpswings-ai-connect' ), $view['site_name'] ) );
?>
</title>
<?php wp_print_styles( 'wps-ai-consent' ); ?>
</head>
<body class="wps-ai-consent">
<main class="wps-ai-consent__page">
	<p class="wps-ai-consent__site"><?php echo esc_html( $view['site_name'] . ' · ' . $view['site_host'] ); ?></p>

	<?php if ( $view['expired'] ) : ?>
	<section class="wps-ai-consent__card wps-ai-consent__card--message" aria-labelledby="wps-ai-consent-title">
		<h1 id="wps-ai-consent-title"><?php esc_html_e( 'This request expired', 'wpswings-ai-connect' ); ?></h1>
		<p><?php esc_html_e( 'This request expired. Start again from your AI app. Nothing on your site changed.', 'wpswings-ai-connect' ); ?></p>
	</section>
	<?php else : ?>
	<section class="wps-ai-consent__card" aria-labelledby="wps-ai-consent-title">
		<div class="wps-ai-consent__header">
			<svg width="28" height="28" viewBox="0 0 28 28" aria-hidden="true" focusable="false"><rect width="28" height="28" rx="8" fill="#4B32E0"></rect><path d="M7 18c3.2-7 10.8-7 14 0" stroke="#fff" stroke-width="2.6" fill="none" stroke-linecap="round"></path><circle cx="20.5" cy="9" r="2.4" fill="#FFB547"></circle></svg>
			<span class="wps-ai-consent__brand"><?php echo esc_html( $view['brand'] ); ?></span>
			<span class="wps-ai-consent__kind"><?php esc_html_e( 'Access request', 'wpswings-ai-connect' ); ?></span>
		</div>
		<div class="wps-ai-consent__body">
			<div class="wps-ai-consent__intro">
				<h1 id="wps-ai-consent-title">
				<?php
				/* translators: 1: AI app name, 2: site name. */
				echo esc_html( sprintf( __( '%1$s wants to access %2$s', 'wpswings-ai-connect' ), $view['client_name'], $view['site_name'] ) );
				?>
				</h1>
				<div class="wps-ai-consent__chips">
					<?php if ( $view['verified'] ) : ?>
					<span class="wps-ai-consent__chip wps-ai-consent__chip--verified"><span aria-hidden="true">✓ </span><span class="screen-reader-text"><?php esc_html_e( 'Verified:', 'wpswings-ai-connect' ); ?> </span><?php echo esc_html( $view['domain'] ); ?></span>
					<?php else : ?>
					<span class="wps-ai-consent__chip wps-ai-consent__chip--unverified">
						<?php
						/* translators: %s: domain of the AI app. */
						echo esc_html( sprintf( __( 'Unverified · %s', 'wpswings-ai-connect' ), $view['domain'] ) );
						?>
					</span>
					<?php endif; ?>
					<span class="wps-ai-consent__chip">
						<?php
						/* translators: %s: display name of the signed-in user. */
						echo esc_html( sprintf( __( 'Acts as %s', 'wpswings-ai-connect' ), $view['display_name'] ) );
						?>
					</span>
				</div>
			</div>

			<?php if ( $wps_ai_scopes ) : ?>
			<ul class="wps-ai-consent__scopes" aria-label="<?php esc_attr_e( 'Access this app will get', 'wpswings-ai-connect' ); ?>">
				<?php foreach ( $wps_ai_scopes as $wps_ai_scope ) : ?>
					<?php
					if ( ! isset( $wps_ai_rows[ $wps_ai_scope ] ) ) {
						continue;
					}
					$wps_ai_row = $wps_ai_rows[ $wps_ai_scope ];
					?>
				<li>
					<span class="wps-ai-consent__letter" aria-hidden="true"><?php echo esc_html( $wps_ai_row['letter'] ); ?></span>
					<div>
						<div class="wps-ai-consent__scope-title"><?php echo esc_html( $wps_ai_row['title'] ); ?></div>
						<?php if ( '' !== $wps_ai_row['detail'] ) : ?>
						<div class="wps-ai-consent__scope-detail"><?php echo esc_html( $wps_ai_row['detail'] ); ?></div>
						<?php endif; ?>
					</div>
				</li>
				<?php endforeach; ?>
			</ul>
			<?php endif; ?>

			<?php if ( ! $wps_ai_scopes ) : ?>
			<p class="wps-ai-consent__note"><?php esc_html_e( 'Your account cannot grant any of the access this app asked for.', 'wpswings-ai-connect' ); ?></p>
			<?php elseif ( $view['narrowed'] && array( 'wps.read' ) === $wps_ai_scopes ) : ?>
			<p class="wps-ai-consent__note"><?php esc_html_e( 'Your account can grant read access only.', 'wpswings-ai-connect' ); ?></p>
			<?php elseif ( $view['narrowed'] ) : ?>
			<p class="wps-ai-consent__note"><?php esc_html_e( 'Your account can grant only the access listed above.', 'wpswings-ai-connect' ); ?></p>
			<?php endif; ?>

			<form class="wps-ai-consent__actions" method="post" action="<?php echo esc_url( $view['action'] ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( \WPSwings\AIConnect\Auth\ConsentPage::ACTION ); ?>">
				<input type="hidden" name="request" value="<?php echo esc_attr( $view['key'] ); ?>">
				<?php wp_nonce_field( \WPSwings\AIConnect\Auth\ConsentPage::ACTION . '_' . $view['key'], '_wpnonce', false ); ?>
				<button type="submit" name="decision" value="deny" class="wps-ai-consent__button"><?php esc_html_e( 'Deny', 'wpswings-ai-connect' ); ?></button>
				<?php if ( $wps_ai_scopes ) : ?>
				<button type="submit" name="decision" value="approve" class="wps-ai-consent__button wps-ai-consent__button--primary"><?php esc_html_e( 'Approve', 'wpswings-ai-connect' ); ?></button>
				<?php endif; ?>
			</form>

			<p class="wps-ai-consent__footer">
				<?php
				if ( $view['can_revoke'] ) {
					/* translators: %s: plugin name. */
					echo esc_html( sprintf( __( 'You can revoke access at any time in %s › Connections.', 'wpswings-ai-connect' ), $view['brand'] ) );
				} else {
					esc_html_e( 'Ask your site administrator to revoke access.', 'wpswings-ai-connect' );
				}
				?>
			</p>
		</div>
	</section>
	<?php endif; ?>

	<p class="wps-ai-consent__signed-in">
		<?php
		/* translators: %s: display name of the signed-in user. */
		echo esc_html( sprintf( __( 'Signed in as %s', 'wpswings-ai-connect' ), $view['display_name'] ) );
		?>
		· <a href="<?php echo esc_url( $view['logout_url'] ); ?>"><?php esc_html_e( 'Not you? Log out', 'wpswings-ai-connect' ); ?></a>
	</p>
	<p class="wps-ai-consent__secured">
		<?php
		/* translators: %s: plugin name. */
		echo esc_html( sprintf( __( 'Secured by %s', 'wpswings-ai-connect' ), $view['brand'] ) );
		?>
	</p>
</main>
</body>
</html>

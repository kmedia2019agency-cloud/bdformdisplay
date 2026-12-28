<?php
/**
 * Plugin Name:       BDFormDisplay
 * Description:       Shows the latest Breakdance form submissions in a WordPress Dashboard widget for administrators and editors, with Mark as read / Mark all as read. Nothing is ever sent to the person who submitted the form.
 * Version:           1.2.1
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Kiely Media
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bdformdisplay
 * Update URI:        https://github.com/kmedia2019agency-cloud/bdformdisplay
 */

namespace Kmedia\BDFormDisplay;

defined( 'ABSPATH' ) || exit;

const VERSION       = '1.2.1';
const CAP           = 'bdformdisplay_view_submissions';
const POST_TYPE     = 'breakdance_form_res';
const LIMIT         = 5;
const NONCE         = 'bdfd_widget';
const AJAX_LIST     = 'bdfd_list';
const AJAX_STATUS   = 'bdfd_set_status';
const AJAX_MARK_ALL = 'bdfd_mark_all';
const AJAX_DELETE   = 'bdfd_delete';
const STATUSES      = array( 'unread', 'read' );
const OPT_SYNC      = 'bdfd_caps_synced';
const FORMS_CACHE   = 'bdfd_forms';
const FORMS_TTL     = 600; // Seconds. Also cleared whenever a submission is added, changed or deleted.

/* -------------------------------------------------------------------------
 * Activation: grant the viewing capability to administrators and editors.
 * ---------------------------------------------------------------------- */

/**
 * Roles that may view the widget. Filterable with `bdfd_roles`.
 *
 * @return string[] Sorted role names.
 */
function granted_roles() {
	$roles = array_values( array_unique( array_filter( (array) apply_filters( 'bdfd_roles', array( 'administrator', 'editor' ) ), 'is_string' ) ) );
	sort( $roles );
	return $roles;
}

/**
 * Give the capability to the granted roles on the current site. Roles this plugin
 * granted before but that are no longer in the list lose it again; a capability
 * added by hand (for example with a role editor) to any other role is left alone.
 */
function sync_caps() {
	$saved    = get_option( OPT_SYNC );
	$previous = is_array( $saved ) && isset( $saved['roles'] ) ? (array) $saved['roles'] : array();
	$granted  = granted_roles();

	foreach ( array_diff( $previous, $granted ) as $role_name ) {
		$role = get_role( $role_name );
		if ( $role ) {
			$role->remove_cap( CAP );
		}
	}
	foreach ( $granted as $role_name ) {
		$role = get_role( $role_name );
		if ( $role ) {
			$role->add_cap( CAP );
		}
	}

	update_option( OPT_SYNC, array( 'version' => VERSION, 'roles' => $granted ) );

	// Let the change apply to the current user on this request, not only the next one.
	if ( is_user_logged_in() ) {
		wp_get_current_user()->get_role_caps();
	}
}

/** Remove the capability from every role on the current site and forget the plugin's settings. */
function remove_caps() {
	foreach ( wp_roles()->role_objects as $role ) {
		$role->remove_cap( CAP );
	}
	delete_option( OPT_SYNC );
	delete_transient( FORMS_CACHE );
}

/** Run a callback on every site of the network (network-wide activation), or just this site. */
function for_each_site( $network_wide, callable $callback ) {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => 0,
				'network_id' => get_current_network_id(),
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$callback();
			restore_current_blog();
		}
		return;
	}
	$callback();
}

function activate( $network_wide = false ) {
	for_each_site( $network_wide, __NAMESPACE__ . '\\sync_caps' );
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );

function deactivate( $network_wide = false ) {
	for_each_site( $network_wide, __NAMESPACE__ . '\\remove_caps' );
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );

/**
 * Activation hooks do not run when a plugin is updated, when a new site joins a
 * network where the plugin is network-active, or when the `bdfd_roles` filter
 * changes. Re-apply the roles on the first admin request after any of those.
 */
function maybe_sync_caps() {
	$saved = get_option( OPT_SYNC );
	if ( ! is_array( $saved ) || ( $saved['version'] ?? '' ) !== VERSION || ( $saved['roles'] ?? null ) !== granted_roles() ) {
		sync_caps();
	}
}
add_action( 'admin_init', __NAMESPACE__ . '\\maybe_sync_caps' );

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

function breakdance_ready() {
	return post_type_exists( POST_TYPE ) && function_exists( '\\Breakdance\\Forms\\Submission\\getMeta' );
}

/** Breakdance's own capability for its Form Submissions screens (manage_options by default). */
function breakdance_capability() {
	if ( function_exists( '\\Breakdance\\Forms\\Submission\\getFormSubmissionCapability' ) ) {
		return (string) \Breakdance\Forms\Submission\getFormSubmissionCapability();
	}
	return 'manage_options';
}

/** Can the current user open Breakdance's full submission screens? */
function can_manage() {
	return current_user_can( breakdance_capability() );
}

/** Can the current user see the widget? */
function can_view() {
	return is_user_logged_in() && ( current_user_can( CAP ) || can_manage() );
}

function meta_key( $key ) {
	$prefix = '_breakdance_';
	if ( function_exists( '\\Breakdance\\BreakdanceOxygen\\Strings\\__bdox' ) ) {
		$prefix = (string) \Breakdance\BreakdanceOxygen\Strings\__bdox( '_meta_prefix' );
	}
	return $prefix . $key;
}

function count_unread() {
	$counts = wp_count_posts( POST_TYPE );
	return isset( $counts->unread ) ? (int) $counts->unread : 0;
}

/**
 * Length-capped, valid UTF-8 string. Kept exactly as the visitor typed it:
 * the widget script only ever writes it with textContent, so it can never run as HTML.
 */
function clean_text( $value, $max = 5000 ) {
	if ( is_array( $value ) ) {
		$value = implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
	}
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	$value = wp_check_invalid_utf8( (string) $value, true );
	return mb_substr( trim( $value ), 0, $max );
}

/* -------------------------------------------------------------------------
 * Data
 * ---------------------------------------------------------------------- */

/**
 * Forms that have submissions, newest first.
 *
 * @return array<int, array{key:string,label:string,total:int}>
 */
function get_forms() {
	$cached = get_transient( FORMS_CACHE );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	global $wpdb;

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT pm1.meta_value AS page_id, pm2.meta_value AS form_id, COUNT(*) AS total, MAX(p.ID) AS latest
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm1 ON pm1.post_id = p.ID AND pm1.meta_key = %s
			 INNER JOIN {$wpdb->postmeta} pm2 ON pm2.post_id = p.ID AND pm2.meta_key = %s
			 WHERE p.post_type = %s AND p.post_status IN ('unread','read')
			 GROUP BY pm1.meta_value, pm2.meta_value
			 ORDER BY latest DESC
			 LIMIT 20",
			meta_key( 'post_id' ),
			meta_key( 'form_id' ),
			POST_TYPE
		)
	);

	$forms = array();
	$names = array();
	foreach ( (array) $rows as $row ) {
		$page_id  = absint( $row->page_id );
		$form_id  = absint( $row->form_id );
		$settings = get_post_meta( (int) $row->latest, meta_key( 'form_settings' ), true );
		$label    = is_array( $settings ) && ! empty( $settings['form']['form_name'] ) ? clean_text( $settings['form']['form_name'], 80 ) : '';
		if ( '' === $label ) {
			$label = clean_text( get_the_title( $page_id ), 80 );
		}
		if ( '' === $label ) {
			$label = __( 'Form', 'bdformdisplay' ) . ' ' . $form_id;
		}
		$names[ $label ] = ( $names[ $label ] ?? 0 ) + 1;
		$forms[]         = array(
			'key'   => $page_id . '_' . $form_id,
			'label' => $label,
			'page'  => clean_text( get_the_title( $page_id ), 80 ),
			'total' => (int) $row->total,
		);
	}

	// Two forms with the same name: add the page title so they can be told apart.
	foreach ( $forms as &$form ) {
		if ( $names[ $form['label'] ] > 1 && '' !== $form['page'] ) {
			$form['label'] .= ' (' . $form['page'] . ')';
		}
		unset( $form['page'] );
	}
	unset( $form );

	set_transient( FORMS_CACHE, $forms, FORMS_TTL );
	return $forms;
}

/** A submission was added, changed status in Breakdance, trashed or restored. */
function forms_cache_on_transition( $new_status, $old_status, $post ) {
	if ( $post instanceof \WP_Post && POST_TYPE === $post->post_type ) {
		delete_transient( FORMS_CACHE );
	}
}
add_action( 'transition_post_status', __NAMESPACE__ . '\\forms_cache_on_transition', 10, 3 );

/** A submission was permanently deleted. */
function forms_cache_on_delete( $post_id, $post = null ) {
	if ( $post instanceof \WP_Post && POST_TYPE === $post->post_type ) {
		delete_transient( FORMS_CACHE );
	}
}
add_action( 'deleted_post', __NAMESPACE__ . '\\forms_cache_on_delete', 10, 2 );

/**
 * Pick the sender's name from the form's text fields.
 *
 * Prefers a field labelled just "Name" / "Your name" / "Full name", then joins
 * "First name" and "Last name" / "Surname", then any other label containing
 * "name" that is not about a company, website, file and so on.
 *
 * @param array<int, array{0:string,1:string}> $candidates [label, value] pairs, in form order, values not empty.
 */
function pick_name( array $candidates ) {
	$not_a_person = '/\b(company|business|organi[sz]ation|firm|trading|site|website|domain|project|product|street|road|building|file|user|pet|event|team|school|venue)\b/';
	$first        = '';
	$last         = '';
	$other        = '';

	foreach ( $candidates as $candidate ) {
		list( $label, $value ) = $candidate;
		$label = strtolower( trim( $label, " \t*:" ) );

		if ( preg_match( '/^(your |full |contact |the )?name$/', $label ) ) {
			return $value;
		}
		if ( '' === $first && preg_match( '/\b(first|given)\s*name\b|\bforename\b/', $label ) ) {
			$first = $value;
		} elseif ( '' === $last && preg_match( '/\b(last|family)\s*name\b|\bsurname\b/', $label ) ) {
			$last = $value;
		} elseif ( '' === $other && false !== strpos( $label, 'name' ) && ! preg_match( $not_a_person, $label ) ) {
			$other = $value;
		}
	}

	if ( '' !== $first ) {
		return trim( $first . ' ' . $last );
	}
	return '' !== $other ? $other : $last;
}

/**
 * One submission, reduced to what the widget shows.
 */
function format_submission( \WP_Post $post ) {
	$meta = \Breakdance\Forms\Submission\getMeta( $post->ID );
	if ( ! is_array( $meta ) ) {
		$meta = array();
	}

	$skip   = array( 'html', 'step', 'hidden', 'hpinput', 'password' );
	$fields = array();
	$texts  = array();
	$text1  = '';
	$email  = '';
	$tel    = '';
	$choice = '';
	$long   = '';

	$form_fields = isset( $meta['form'] ) && is_array( $meta['form'] ) ? $meta['form'] : array();

	if ( $form_fields ) {
		foreach ( $form_fields as $field ) {
			$type  = isset( $field['type'] ) ? (string) $field['type'] : 'text';
			$label = clean_text( $field['label'] ?? ( $field['advanced']['id'] ?? '' ), 120 );
			if ( in_array( $type, $skip, true ) || '' === $label ) {
				continue;
			}
			if ( 'file' === $type ) {
				continue; // Uploads are counted separately and only shown in Breakdance's own screen.
			}
			$value    = clean_text( $field['value'] ?? '' );
			$fields[] = array( 'label' => $label, 'value' => $value );

			if ( '' === $value ) {
				continue;
			}
			if ( 'text' === $type ) {
				$texts[] = array( $label, $value );
				if ( '' === $text1 ) {
					$text1 = $value;
				}
			}
			if ( 'email' === $type && '' === $email && is_email( $value ) && ! preg_match( '/[?&#%]/', $value ) ) {
				$email = $value;
			}
			if ( 'tel' === $type && '' === $tel ) {
				$tel = $value;
			}
			$option_count = isset( $field['options'] ) && is_array( $field['options'] ) ? count( $field['options'] ) : 0;
			if ( in_array( $type, array( 'checkbox', 'select', 'radio' ), true ) && $option_count > 1 && '' === $choice ) {
				$choice = $value;
			}
			if ( 'textarea' === $type && '' === $long ) {
				$long = $value;
			}
		}
	} elseif ( isset( $meta['fields'] ) && is_array( $meta['fields'] ) ) {
		// Fallback when the form's settings are missing: show the raw values.
		foreach ( $meta['fields'] as $key => $value ) {
			if ( in_array( (string) $key, array( 'hpname', 'csrfToken' ), true ) ) {
				continue;
			}
			$fields[] = array(
				'label' => clean_text( ucwords( str_replace( array( '_', '-' ), ' ', (string) $key ) ), 120 ),
				'value' => clean_text( $value ),
			);
		}
	}

	$name = pick_name( $texts );
	if ( '' === $name ) {
		$name = '' !== $text1 ? $text1 : clean_text( get_the_title( $post ), 120 );
	}

	$summary = implode( ' · ', array_filter( array( $choice, $long ) ) );
	if ( '' === $summary ) {
		$summary = implode( ' · ', array_filter( wp_list_pluck( array_slice( $fields, 0, 3 ), 'value' ) ) );
	}

	$timestamp = (int) get_post_time( 'U', true, $post );
	$is_recent = ( time() - $timestamp ) < DAY_IN_SECONDS;
	$format    = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

	$uploads = get_post_meta( $post->ID, meta_key( 'uploads' ), true );

	return array(
		'id'       => (int) $post->ID,
		'status'   => 'unread' === $post->post_status ? 'unread' : 'read',
		'name'     => mb_substr( $name, 0, 120 ),
		'form'     => clean_text( $meta['formName'] ?? '', 80 ),
		'page'     => clean_text( $meta['postTitle'] ?? '', 120 ),
		'when'     => $is_recent
			/* translators: %s: human-readable time difference, e.g. "5 mins" */
			? sprintf( __( '%s ago', 'bdformdisplay' ), human_time_diff( $timestamp ) )
			: wp_date( get_option( 'date_format' ), $timestamp ),
		'date'     => wp_date( $format, $timestamp ),
		'day'      => wp_date( get_option( 'date_format' ), $timestamp ),
		'ts'       => $timestamp,
		'summary'  => mb_substr( $summary, 0, 200 ),
		'fields'   => $fields,
		'email'    => $email,
		'tel'      => $tel,
		'telHref'  => preg_replace( '/[^0-9+]/', '', $tel ),
		'files'    => is_array( $uploads ) ? count( $uploads ) : 0,
		'canDelete' => can_manage(),
		'viewUrl'  => can_manage() ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
	);
}

/**
 * Everything the widget needs for one view.
 *
 * @param string $form_key   "all" or "<pageId>_<formId>".
 * @param bool   $unread_only Only unread submissions.
 */
function get_payload( $form_key, $unread_only ) {
	$args = array(
		'post_type'           => POST_TYPE,
		'post_status'         => $unread_only ? array( 'unread' ) : STATUSES,
		'posts_per_page'      => LIMIT,
		'orderby'             => 'date',
		'order'               => 'DESC',
		'no_found_rows'       => true,
		'ignore_sticky_posts' => true,
	);

	if ( 'all' !== $form_key && preg_match( '/^(\d+)_(\d+)$/', $form_key, $m ) ) {
		$args['meta_query'] = array(
			'relation' => 'AND',
			array( 'key' => meta_key( 'post_id' ), 'value' => (int) $m[1] ),
			array( 'key' => meta_key( 'form_id' ), 'value' => (int) $m[2] ),
		);
	} else {
		$form_key = 'all';
	}

	$query = new \WP_Query( $args );

	return array(
		'form'       => $form_key,
		'unreadOnly' => (bool) $unread_only,
		'unread'     => count_unread(),
		'forms'      => get_forms(),
		'rows'       => array_map( __NAMESPACE__ . '\\format_submission', $query->posts ),
	);
}

/* -------------------------------------------------------------------------
 * Dashboard widget
 * ---------------------------------------------------------------------- */

function register_widget() {
	if ( ! can_view() ) {
		return;
	}
	$unread = breakdance_ready() ? count_unread() : 0;
	$title  = esc_html__( 'Form Submissions', 'bdformdisplay' )
		. ' <span class="bdfd-badge"' . ( $unread ? '' : ' hidden' ) . '>'
		/* translators: %s: number of unread submissions */
		. esc_html( sprintf( __( '%s unread', 'bdformdisplay' ), number_format_i18n( $unread ) ) )
		. '</span>';

	wp_add_dashboard_widget( 'bdfd_widget', $title, __NAMESPACE__ . '\\render_widget', null, null, 'normal', 'high' );
}
add_action( 'wp_dashboard_setup', __NAMESPACE__ . '\\register_widget' );

function render_widget() {
	if ( ! can_view() ) {
		return;
	}
	if ( ! breakdance_ready() ) {
		echo '<p>' . esc_html__( 'Breakdance is not active, so there are no form submissions to show.', 'bdformdisplay' ) . '</p>';
		return;
	}
	?>
	<div class="bdfd" data-bdfd>
		<div class="bdfd-toolbar">
			<div class="bdfd-tabs" role="group" aria-label="<?php esc_attr_e( 'Filter by form', 'bdformdisplay' ); ?>"></div>
			<div class="bdfd-toolbar-actions">
				<button type="button" class="button bdfd-mark-all" hidden><?php esc_html_e( 'Mark all as read', 'bdformdisplay' ); ?></button>
				<label class="bdfd-unread-toggle">
					<input type="checkbox" class="bdfd-unread-only">
					<?php esc_html_e( 'Unread only', 'bdformdisplay' ); ?>
				</label>
			</div>
		</div>
		<p class="bdfd-error" role="alert" hidden></p>
		<p class="screen-reader-text bdfd-live" aria-live="polite" aria-atomic="true"></p>
		<p class="bdfd-empty" hidden><?php esc_html_e( 'No submissions to show.', 'bdformdisplay' ); ?></p>
		<ul class="bdfd-list" aria-busy="false"></ul>
		<div class="bdfd-footer">
			<span>
				<?php
				/* translators: %d: number of submissions shown */
				echo esc_html( sprintf( __( 'Showing the %d most recent', 'bdformdisplay' ), LIMIT ) );
				?>
			</span>
			<?php if ( can_manage() ) : ?>
				<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . POST_TYPE ) ); ?>"><?php esc_html_e( 'View all submissions', 'bdformdisplay' ); ?></a>
			<?php endif; ?>
		</div>
		<noscript><p><?php esc_html_e( 'Turn on JavaScript to see form submissions here.', 'bdformdisplay' ); ?></p></noscript>
	</div>
	<?php
}

function enqueue_assets( $hook ) {
	if ( 'index.php' !== $hook || ! can_view() || ! breakdance_ready() ) {
		return;
	}
	$base = plugin_dir_url( __FILE__ ) . 'assets/';
	wp_enqueue_style( 'bdfd-widget', $base . 'widget.css', array(), VERSION );
	wp_enqueue_script( 'bdfd-widget', $base . 'widget.js', array(), VERSION, true );

	$config = array(
		'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
		'adminUrl' => admin_url(),
		'nonce'    => wp_create_nonce( NONCE ),
		'now'      => time(),
		'actions'  => array( 'list' => AJAX_LIST, 'status' => AJAX_STATUS, 'markAll' => AJAX_MARK_ALL, 'delete' => AJAX_DELETE ),
		'initial'  => get_payload( 'all', false ),
		'i18n'     => array(
			'allForms'     => __( 'All forms', 'bdformdisplay' ),
			'unread'       => __( 'Unread', 'bdformdisplay' ),
			/* translators: %s: number of unread submissions */
			'unreadCount'  => __( '%s unread', 'bdformdisplay' ),
			'replyByEmail' => __( 'Reply by email', 'bdformdisplay' ),
			/* translators: %s: phone number */
			'call'         => __( 'Call %s', 'bdformdisplay' ),
			'markRead'     => __( 'Mark as read', 'bdformdisplay' ),
			/* translators: %s: name of the person who sent the form */
			'markReadFor'  => __( 'Mark %s as read', 'bdformdisplay' ),
			'markUnread'   => __( 'Mark as unread', 'bdformdisplay' ),
			'openFull'     => __( 'Open full submission', 'bdformdisplay' ),
			/* translators: 1: page title, 2: date and time */
			'sentFrom'     => __( 'Sent from the %1$s page · %2$s', 'bdformdisplay' ),
			/* translators: %d: number of uploaded files */
			'files'        => __( '%d uploaded file(s) – open the full submission to see them.', 'bdformdisplay' ),
			'delete'       => __( 'Delete', 'bdformdisplay' ),
			/* translators: %s: name of the person who sent the form */
			'deleteConfirm' => __( 'Move the submission from %s to the Trash? You can restore it from the Trash in Breakdance.', 'bdformdisplay' ),
			'deleteError'  => __( 'Could not delete this submission. Please refresh the page.', 'bdformdisplay' ),
			'loadError'    => __( 'Could not load submissions. Please refresh the page.', 'bdformdisplay' ),
			'saveError'    => __( 'Could not update this submission. Please refresh the page.', 'bdformdisplay' ),
		),
	);

	wp_add_inline_script(
		'bdfd-widget',
		'window.bdfdConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
		'before'
	);
}
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_assets' );

/* -------------------------------------------------------------------------
 * AJAX (logged-in users only — there are no wp_ajax_nopriv_ handlers)
 * ---------------------------------------------------------------------- */

function guard_request() {
	if ( ! check_ajax_referer( NONCE, 'nonce', false ) ) {
		wp_send_json_error( array( 'message' => 'invalid_nonce' ), 403 );
	}
	if ( ! can_view() || ! breakdance_ready() ) {
		wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
	}
}

function ajax_list() {
	guard_request();
	$form   = isset( $_POST['form'] ) ? sanitize_text_field( wp_unslash( $_POST['form'] ) ) : 'all';
	$unread = isset( $_POST['unread'] ) && '1' === $_POST['unread'];
	if ( 'all' !== $form && ! preg_match( '/^\d+_\d+$/', $form ) ) {
		$form = 'all';
	}
	wp_send_json_success( get_payload( $form, $unread ) );
}
add_action( 'wp_ajax_' . AJAX_LIST, __NAMESPACE__ . '\\ajax_list' );

/**
 * Change a submission between read and unread.
 *
 * Writes the status column directly instead of calling wp_update_post(), so no
 * save/transition hooks run: nothing can be emailed or sent as a side effect,
 * and Breakdance's own save handler cannot touch the stored answers.
 */
function ajax_set_status() {
	guard_request();
	$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

	if ( ! $id || ! in_array( $status, STATUSES, true ) ) {
		wp_send_json_error( array( 'message' => 'bad_request' ), 400 );
	}

	$post = get_post( $id );
	if ( ! $post || POST_TYPE !== $post->post_type || ! in_array( $post->post_status, STATUSES, true ) ) {
		wp_send_json_error( array( 'message' => 'not_found' ), 404 );
	}

	if ( $post->post_status !== $status ) {
		global $wpdb;
		$updated = $wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id, 'post_type' => POST_TYPE ), array( '%s' ), array( '%d', '%s' ) );
		if ( false === $updated ) {
			wp_send_json_error( array( 'message' => 'db_error' ), 500 );
		}
		clean_post_cache( $id );
		flush_counts();
	}

	wp_send_json_success( array( 'id' => $id, 'status' => $status, 'unread' => count_unread() ) );
}
add_action( 'wp_ajax_' . AJAX_STATUS, __NAMESPACE__ . '\\ajax_set_status' );

/**
 * Mark every unread submission as read — all forms, or only the form being viewed.
 * Same direct status write as above, so no hooks or notifications run.
 */
function ajax_mark_all() {
	guard_request();
	global $wpdb;

	$form = isset( $_POST['form'] ) ? sanitize_text_field( wp_unslash( $_POST['form'] ) ) : 'all';

	if ( 'all' !== $form && ! preg_match( '/^\d+_\d+$/', $form ) ) {
		wp_send_json_error( array( 'message' => 'bad_request' ), 400 );
	}

	if ( preg_match( '/^(\d+)_(\d+)$/', $form, $m ) ) {
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm1 ON pm1.post_id = p.ID AND pm1.meta_key = %s AND pm1.meta_value = %s
				 INNER JOIN {$wpdb->postmeta} pm2 ON pm2.post_id = p.ID AND pm2.meta_key = %s AND pm2.meta_value = %s
				 WHERE p.post_type = %s AND p.post_status = 'unread'",
				meta_key( 'post_id' ),
				(string) (int) $m[1],
				meta_key( 'form_id' ),
				(string) (int) $m[2],
				POST_TYPE
			)
		);
	} else {
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'unread'", POST_TYPE )
		);
	}

	$ids    = array_map( 'absint', (array) $ids );
	$marked = 0;

	foreach ( array_chunk( $ids, 200 ) as $chunk ) {
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		$result       = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_status = 'read' WHERE post_type = %s AND post_status = 'unread' AND ID IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
				array_merge( array( POST_TYPE ), $chunk )
			)
		);
		if ( false === $result ) {
			wp_send_json_error( array( 'message' => 'db_error' ), 500 );
		}
		$marked += (int) $result;
		foreach ( $chunk as $id ) {
			clean_post_cache( $id );
		}
	}

	flush_counts();
	wp_send_json_success( array( 'marked' => $marked, 'unread' => count_unread() ) );
}
add_action( 'wp_ajax_' . AJAX_MARK_ALL, __NAMESPACE__ . '\\ajax_mark_all' );

/**
 * Move a submission to the Trash. Only for users who can manage Breakdance's own
 * Form Submissions screens (administrators by default); editors can view but not delete.
 * The submission is trashed, not erased, so it can be restored from the Trash,
 * unless the site has set EMPTY_TRASH_DAYS to 0, in which case WordPress deletes it for good.
 */
function ajax_delete() {
	guard_request();
	if ( ! can_manage() ) {
		wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
	}
	$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( ! $id ) {
		wp_send_json_error( array( 'message' => 'bad_request' ), 400 );
	}
	$post = get_post( $id );
	if ( ! $post || POST_TYPE !== $post->post_type || ! in_array( $post->post_status, STATUSES, true ) ) {
		wp_send_json_error( array( 'message' => 'not_found' ), 404 );
	}
	if ( ! wp_trash_post( $id ) ) {
		wp_send_json_error( array( 'message' => 'delete_failed' ), 500 );
	}
	delete_transient( FORMS_CACHE );
	flush_counts();
	wp_send_json_success( array( 'id' => $id, 'unread' => count_unread() ) );
}
add_action( 'wp_ajax_' . AJAX_DELETE, __NAMESPACE__ . '\\ajax_delete' );

function flush_counts() {
	if ( function_exists( '_count_posts_cache_key' ) ) {
		wp_cache_delete( _count_posts_cache_key( POST_TYPE ), 'counts' );
		wp_cache_delete( _count_posts_cache_key( POST_TYPE, 'readable' ), 'counts' );
	}
}

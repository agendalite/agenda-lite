<?php
/**
 * Core UI/menu/assets helpers extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	\texit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Events;
use LiteCal\Core\Employees;
use LiteCal\Core\Bookings;
use LiteCal\Core\Helpers;

trait AdminCoreUiTrait {
	private static function services_for_nav_menu() {
		$events = Events::all();
		if ( ! is_array( $events ) || empty( $events ) ) {
			return array();
		}

		$order       = get_option( 'litecal_event_order', array() );
		$order_index = array();
		foreach ( (array) $order as $position => $event_id ) {
			$event_id = (int) $event_id;
			if ( $event_id > 0 ) {
				$order_index[ $event_id ] = (int) $position;
			}
		}

		usort(
			$events,
			static function ( $left, $right ) use ( $order_index ) {
				$left_id     = (int) ( $left->id ?? 0 );
				$right_id    = (int) ( $right->id ?? 0 );
				$left_order  = $order_index[ $left_id ] ?? PHP_INT_MAX;
				$right_order = $order_index[ $right_id ] ?? PHP_INT_MAX;
				if ( $left_order !== $right_order ) {
					return $left_order <=> $right_order;
				}
				$left_title  = trim( (string) ( $left->title ?? '' ) );
				$right_title = trim( (string) ( $right->title ?? '' ) );
				return strcasecmp( $left_title, $right_title );
			}
		);

		$services = array();
		foreach ( $events as $event ) {
			$event_id = (int) ( $event->id ?? 0 );
			$slug     = sanitize_title( (string) ( $event->slug ?? '' ) );
			if ( $event_id <= 0 || $slug === '' ) {
				continue;
			}
			$title = trim( (string) ( $event->title ?? '' ) );
			if ( $title === '' ) {
				/* translators: %d: service ID. */
				$title = sprintf( __( 'Servicio #%d', 'agenda-lite' ), $event_id );
			}
			$status = sanitize_key( (string) ( $event->status ?? 'active' ) );
			if ( $status === 'draft' ) {
				$title .= ' (' . __( 'Borrador', 'agenda-lite' ) . ')';
			} elseif ( $status === 'inactive' ) {
				$title .= ' (' . __( 'Inactivo', 'agenda-lite' ) . ')';
			}
			$services[] = array(
				'id'    => $event_id,
				'title' => $title,
				'url'   => home_url( '/' . trim( $slug, '/' ) . '/' ),
			);
		}

		return $services;
	}

	public static function register_services_nav_menu_metabox() {
		if ( ! current_user_can( 'edit_theme_options' ) || ! self::can_manage_events() ) {
			return;
		}
		add_meta_box(
			'add-litecal-services',
			__( 'Servicios', 'agenda-lite' ),
			array( self::class, 'render_services_nav_menu_metabox' ),
			'nav-menus',
			'side',
			'default'
		);
	}

	public static function render_services_nav_menu_metabox() {
		global $nav_menu_selected_id;
		$services = self::services_for_nav_menu();
		?>
		<div id="posttype-litecal-services" class="posttypediv">
			<div id="tabs-panel-posttype-litecal-services-all" class="tabs-panel tabs-panel-active">
				<?php if ( empty( $services ) ) : ?>
					<p><?php esc_html_e( 'No hay servicios creados todavía.', 'agenda-lite' ); ?></p>
				<?php else : ?>
					<ul id="posttype-litecal-services-checklist" class="categorychecklist form-no-clear">
						<?php foreach ( $services as $index => $service ) : ?>
							<?php $menu_item_id = -1 * ( 100000 + (int) $index ); ?>
							<li>
								<label class="menu-item-title">
									<input type="checkbox" class="menu-item-checkbox" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-object-id]" value="<?php echo esc_attr( (string) $service['id'] ); ?>" />
									<?php echo esc_html( (string) $service['title'] ); ?>
								</label>
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-type]" value="custom" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-object]" value="custom" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-db-id]" value="0" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-parent-id]" value="0" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-position]" value="0" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-title]" value="<?php echo esc_attr( (string) $service['title'] ); ?>" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-url]" value="<?php echo esc_url( (string) $service['url'] ); ?>" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-classes]" value="" />
								<input type="hidden" name="menu-item[<?php echo esc_attr( (string) $menu_item_id ); ?>][menu-item-xfn]" value="" />
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			<p class="button-controls wp-clearfix">
				<span class="list-controls hide-if-no-js">
					<input type="checkbox" id="posttype-litecal-services-tab-select-all" class="select-all" />
					<label for="posttype-litecal-services-tab-select-all"><?php esc_html_e( 'Seleccionar todo', 'agenda-lite' ); ?></label>
				</span>
				<span class="add-to-menu">
					<input type="submit" <?php wp_nav_menu_disabled_check( (int) $nav_menu_selected_id ); ?> class="button submit-add-to-menu right" value="<?php esc_attr_e( 'Añadir al menú', 'agenda-lite' ); ?>" name="add-post-type-menu-item" id="submit-posttype-litecal-services" />
					<span class="spinner"></span>
				</span>
			</p>
		</div>
		<?php
	}

	public static function print_services_nav_menu_helper_script() {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		wp_print_inline_script_tag(
			"(function () {var box=document.getElementById('posttype-litecal-services');if(!box)return;var selectAll=box.querySelector('#posttype-litecal-services-tab-select-all');var submit=box.querySelector('#submit-posttype-litecal-services');var items=Array.prototype.slice.call(box.querySelectorAll('.menu-item-checkbox'));if(!items.length)return;var sync=function(){var checkedCount=0;for(var i=0;i<items.length;i+=1){if(items[i].checked)checkedCount+=1;}if(submit){submit.disabled=checkedCount<=0;}if(selectAll){selectAll.checked=checkedCount>0&&checkedCount===items.length;}};if(selectAll){selectAll.addEventListener('change',function(){var nextState=!!selectAll.checked;for(var i=0;i<items.length;i+=1){items[i].checked=nextState;}sync();});}for(var i=0;i<items.length;i+=1){items[i].addEventListener('change',sync);}sync();})();"
		);
		echo "\n";
	}

	public static function customize_services_nav_menu_item_types( $item_types ) {
		if ( ! current_user_can( 'edit_theme_options' ) || ! self::can_manage_events() ) {
			return $item_types;
		}

		$item_types[] = array(
			'title'  => __( 'Servicios', 'agenda-lite' ),
			'type'   => 'custom',
			'object' => 'litecal_service',
		);

		return $item_types;
	}

	public static function customize_services_nav_menu_items( $items, $type, $object, $page ) {
		if ( $type !== 'custom' || $object !== 'litecal_service' ) {
			return $items;
		}
		if ( ! current_user_can( 'edit_theme_options' ) || ! self::can_manage_events() ) {
			return $items;
		}

		$services = self::services_for_nav_menu();
		if ( empty( $services ) ) {
			return $items;
		}

		$page     = max( 1, (int) $page );
		$per_page = 20;
		$offset   = ( $page - 1 ) * $per_page;
		$slice    = array_slice( $services, $offset, $per_page );
		$items    = array();

		foreach ( $slice as $service ) {
			$service_id = (int) ( $service['id'] ?? 0 );
			if ( $service_id <= 0 ) {
				continue;
			}
			$items[] = array(
				'id'          => 'litecal-service-' . $service_id,
				'title'       => (string) ( $service['title'] ?? '' ),
				'type'        => 'custom',
				'type_label'  => __( 'Servicio', 'agenda-lite' ),
				'object'      => 'custom',
				'object_id'   => 0,
				'url'         => esc_url_raw( (string) ( $service['url'] ?? '' ) ),
				'target'      => '',
				'attr_title'  => '',
				'description' => '',
				'classes'     => array(),
				'xfn'         => '',
			);
		}

		return $items;
	}

	public static function configure_phpmailer( $phpmailer ) {
		$settings = get_option( 'litecal_settings', array() );
		$host     = trim( (string) ( $settings['smtp_host'] ?? '' ) );
		if ( $host === '' ) {
			return;
		}
		$port = (int) ( $settings['smtp_port'] ?? 0 );
		$user = trim( (string) ( $settings['smtp_user'] ?? '' ) );
		$pass = (string) ( $settings['smtp_pass'] ?? '' );
		$enc  = sanitize_key( (string) ( $settings['smtp_encryption'] ?? 'none' ) );

		$phpmailer->isSMTP();
		$phpmailer->Host     = $host;
		$phpmailer->SMTPAuth = ( $user !== '' );
		$phpmailer->Username = $user;
		$phpmailer->Password = $pass;
		if ( $port > 0 ) {
			$phpmailer->Port = $port;
		}
		if ( in_array( $enc, array( 'ssl', 'tls' ), true ) ) {
			$phpmailer->SMTPSecure = $enc;
		} else {
			$phpmailer->SMTPSecure  = '';
			$phpmailer->SMTPAutoTLS = true;
		}
	}

	public static function mail_failed( $wp_error ) {
		if ( ! ( $wp_error instanceof \WP_Error ) ) {
			return;
		}
		$data = $wp_error->get_error_data();
		self::email_debug_log(
			'wp_mail_failed',
			array(
				'code'    => (string) $wp_error->get_error_code(),
				'message' => (string) $wp_error->get_error_message(),
				'to'      => is_array( $data['to'] ?? null ) ? implode( ',', array_map( 'sanitize_email', (array) $data['to'] ) ) : sanitize_email( (string) ( $data['to'] ?? '' ) ),
				'subject' => sanitize_text_field( (string) ( $data['subject'] ?? '' ) ),
			)
		);
	}

	public static function profile_avatar_field( $user ) {
		if ( ! ( $user instanceof \WP_User ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$custom_avatar     = esc_url( (string) get_user_meta( $user->ID, 'litecal_profile_avatar_url', true ) );
		$gravatar_fallback = esc_url(
			(string) get_avatar_url(
				(string) $user->user_email,
				array(
					'size'                         => 256,
					'litecal_ignore_custom_avatar' => 1,
				)
			)
		);
		$profile_avatar_js = "(function(){var input=document.getElementById('litecal_profile_avatar_url');var row=document.querySelector('tr.user-profile-picture');var cell=row?row.querySelector('td'):null;var corePreview=cell?cell.querySelector('img.avatar'):null;if(!input||!cell||!corePreview||document.getElementById('litecal-profile-avatar-tools'))return;var avatarImages=Array.prototype.slice.call(document.querySelectorAll('img.avatar'));var avatarOriginals=avatarImages.map(function(img){return{img:img,src:img.getAttribute('src')||'',srcset:img.getAttribute('srcset')||'',sizes:img.getAttribute('sizes')||''};});var applyAvatar=function(url){avatarOriginals.forEach(function(item){if(!item||!item.img)return;if(url){item.img.setAttribute('src',url);item.img.removeAttribute('srcset');item.img.removeAttribute('sizes');}else{if(item.src){item.img.setAttribute('src',item.src);}if(item.srcset){item.img.setAttribute('srcset',item.srcset);}else{item.img.removeAttribute('srcset');}if(item.sizes){item.img.setAttribute('sizes',item.sizes);}else{item.img.removeAttribute('sizes');}}});};if(input.value)applyAvatar(input.value);var gravatarFallback=" . wp_json_encode( $gravatar_fallback ) . ";var tools=document.createElement('p');tools.className='description';tools.id='litecal-profile-avatar-tools';var pickLink=document.createElement('a');pickLink.href='#';pickLink.id='litecal-profile-avatar-pick';pickLink.textContent='Elegir imagen desde la biblioteca';var separator=document.createTextNode(' · ');var removeLink=document.createElement('a');removeLink.href='#';removeLink.id='litecal-profile-avatar-remove';removeLink.textContent='Quitar imagen personalizada';removeLink.style.display=input.value?'':'none';tools.appendChild(pickLink);tools.appendChild(separator);tools.appendChild(removeLink);var gravatarDescription=cell.querySelector('p.description');if(gravatarDescription){cell.insertBefore(tools,gravatarDescription);}else{cell.appendChild(tools);}var openPicker=function(e){e.preventDefault();if(typeof wp==='undefined'||!wp.media){window.alert('No se pudo abrir la biblioteca de medios.');return;}if(!openPicker.frame){openPicker.frame=wp.media({title:'Seleccionar foto',button:{text:'Usar imagen'},multiple:false});openPicker.frame.on('select',function(){var attachment=openPicker.frame.state().get('selection').first().toJSON();if(!attachment||!attachment.url)return;input.value=attachment.url;applyAvatar(attachment.url);removeLink.style.display='';});}openPicker.frame.open();};pickLink.addEventListener('click',openPicker);removeLink.addEventListener('click',function(e){e.preventDefault();input.value='';applyAvatar(gravatarFallback||'');removeLink.style.display='none';});})();";
		?>
		<input type="hidden" id="litecal_profile_avatar_url" name="litecal_profile_avatar_url" value="<?php echo esc_attr( $custom_avatar ); ?>" />
		<?php
		wp_print_inline_script_tag( $profile_avatar_js );
		echo "\n";
	}

	public static function filter_wp_avatar_data( $args, $id_or_email ) {
		if ( ! empty( $args['litecal_ignore_custom_avatar'] ) ) {
			return $args;
		}
		$user_id = self::avatar_user_id_from_mixed( $id_or_email );
		if ( $user_id <= 0 ) {
			return $args;
		}
		$custom_avatar = esc_url_raw( (string) get_user_meta( $user_id, 'litecal_profile_avatar_url', true ) );
		if ( $custom_avatar === '' ) {
			return $args;
		}
		$args['url']          = $custom_avatar;
		$args['found_avatar'] = true;
		return $args;
	}

	private static function avatar_user_id_from_mixed( $id_or_email ) {
		if ( $id_or_email instanceof \WP_User ) {
			return (int) $id_or_email->ID;
		}
		if ( $id_or_email instanceof \WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			if ( ! empty( $id_or_email->user_id ) ) {
				return (int) $id_or_email->user_id;
			}
			$by_email = get_user_by( 'email', (string) $id_or_email->comment_author_email );
			return $by_email instanceof \WP_User ? (int) $by_email->ID : 0;
		}
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}
		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$by_email = get_user_by( 'email', $id_or_email );
			return $by_email instanceof \WP_User ? (int) $by_email->ID : 0;
		}
		return 0;
	}

	public static function save_profile_avatar_field( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'update-user_' . (int) $user_id ) ) {
			return;
		}
		$profile_title = sanitize_text_field( (string) wp_unslash( $_POST['litecal_profile_title'] ?? '' ) );
		if ( $profile_title !== '' ) {
			update_user_meta( $user_id, 'litecal_profile_title', $profile_title );
		} else {
			delete_user_meta( $user_id, 'litecal_profile_title' );
		}
		$avatar_url = esc_url_raw( (string) wp_unslash( $_POST['litecal_profile_avatar_url'] ?? '' ) );
		if ( $avatar_url !== '' ) {
			update_user_meta( $user_id, 'litecal_profile_avatar_url', $avatar_url );
		} else {
			delete_user_meta( $user_id, 'litecal_profile_avatar_url' );
		}
		Employees::sync_booking_manager_users();
		$employee = Employees::get_by_wp_user_id( (int) $user_id, false );
		if ( $employee ) {
			$schedules            = (array) get_option( 'litecal_schedules', array() );
			$default_schedule_id  = (string) get_option( 'litecal_default_schedule', 'default' );
			$requested_schedule   = sanitize_text_field( (string) wp_unslash( $_POST['litecal_profile_schedule_id'] ?? '' ) );
			$next_schedule_id     = $requested_schedule !== '' ? $requested_schedule : $default_schedule_id;
			if ( ! isset( $schedules[ $next_schedule_id ] ) ) {
				$next_schedule_id = isset( $schedules[ $default_schedule_id ] ) ? $default_schedule_id : ( array_key_first( $schedules ) ?: $default_schedule_id );
			}
			Employees::update(
				(int) $employee->id,
				array(
					'schedule_id' => $next_schedule_id,
				)
			);
		}
		Employees::sync_booking_manager_users();
	}

	public static function profile_title_field( $user ) {
		if ( ! ( $user instanceof \WP_User ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		Employees::sync_booking_manager_users();
		$employee = Employees::get_by_wp_user_id( (int) $user->ID, false );
		$roles    = (array) ( $user->roles ?? array() );
		$can_assign_schedule = in_array( 'administrator', $roles, true ) || in_array( Employees::booking_manager_role_slug(), $roles, true );
		$title = sanitize_text_field( (string) get_user_meta( $user->ID, 'litecal_profile_title', true ) );
		if ( $title === '' ) {
			if ( $employee && ! empty( $employee->title ) ) {
				$title = sanitize_text_field( (string) $employee->title );
			}
		}
		$schedules            = self::ordered_schedules( (array) get_option( 'litecal_schedules', array() ) );
		$default_schedule_id  = (string) get_option( 'litecal_default_schedule', 'default' );
		$selected_schedule_id = $employee ? sanitize_text_field( (string) ( $employee->schedule_id ?? '' ) ) : '';
		if ( $selected_schedule_id === '' || ! isset( $schedules[ $selected_schedule_id ] ) ) {
			$selected_schedule_id = isset( $schedules[ $default_schedule_id ] ) ? $default_schedule_id : ( array_key_first( $schedules ) ?: $default_schedule_id );
		}
		$profile_title_js = "(function(){var table=document.getElementById('litecal-profile-title-table');var displayNameRow=document.querySelector('tr.user-display-name-wrap');if(!table||!displayNameRow||!displayNameRow.parentNode)return;var rows=Array.prototype.slice.call(table.querySelectorAll('tbody > tr'));if(!rows.length)return;var parent=displayNameRow.parentNode;var insertAfter=displayNameRow;rows.forEach(function(row){parent.insertBefore(row,insertAfter.nextSibling);insertAfter=row;});if(table&&table.parentNode){table.parentNode.removeChild(table);}})();";
		?>
		<table class="form-table" id="litecal-profile-title-table">
			<tbody>
				<tr class="user-litecal-title-wrap">
					<th><label for="litecal_profile_title"><?php esc_html_e( 'Cargo o slogan (Agenda Lite)', 'agenda-lite' ); ?></label></th>
					<td>
						<input type="text" name="litecal_profile_title" id="litecal_profile_title" class="regular-text" value="<?php echo esc_attr( $title ); ?>" />
						<p class="description"><?php esc_html_e( 'Este texto se mostrará en Agenda Lite para este profesional.', 'agenda-lite' ); ?></p>
					</td>
				</tr>
				<?php if ( $can_assign_schedule ) : ?>
				<tr class="user-litecal-schedule-wrap">
					<th><label for="litecal_profile_schedule_id"><?php esc_html_e( 'Horario asignado', 'agenda-lite' ); ?></label></th>
					<td>
						<select name="litecal_profile_schedule_id" id="litecal_profile_schedule_id" class="regular-text">
							<?php foreach ( $schedules as $schedule_id => $schedule ) : ?>
								<?php
								$schedule_name = trim( (string) ( $schedule['name'] ?? $schedule_id ) );
								if ( (string) $schedule_id === (string) $default_schedule_id ) {
									$schedule_name .= ' (' . __( 'Predeterminado', 'agenda-lite' ) . ')';
								}
								?>
								<option value="<?php echo esc_attr( $schedule_id ); ?>" <?php selected( (string) $selected_schedule_id, (string) $schedule_id ); ?>><?php echo esc_html( $schedule_name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Este horario se usará para calcular la disponibilidad de los servicios asignados a este profesional.', 'agenda-lite' ); ?></p>
					</td>
				</tr>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
		wp_print_inline_script_tag( $profile_title_js );
		echo "\n";
	}

	public static function menu() {
		global $submenu;
		if ( function_exists( 'litecal_sync_caps' ) ) {
			litecal_sync_caps();
		}
		$cap           = current_user_can( 'manage_options' ) ? 'manage_options' : self::capability();
		$staff_limited = ! self::can_manage() && self::is_booking_manager_user();
			if ( $staff_limited ) {
			add_menu_page( __( 'Agenda Lite', 'agenda-lite' ), __( 'Agenda Lite', 'agenda-lite' ), 'read', 'litecal-dashboard', array( self::class, 'dashboard' ), LITECAL_URL . 'assets/admin/ico.svg', 3 );
			remove_submenu_page( 'litecal-dashboard', 'litecal-dashboard' );
			add_submenu_page( 'litecal-dashboard', __( 'Mi Calendario', 'agenda-lite' ), __( 'Mi Calendario', 'agenda-lite' ), 'read', 'litecal-dashboard', array( self::class, 'dashboard' ) );
			add_submenu_page( 'litecal-dashboard', __( 'Mis Reservas', 'agenda-lite' ), __( 'Mis Reservas', 'agenda-lite' ), 'read', 'litecal-bookings', array( self::class, 'bookings' ) );
			add_submenu_page( 'litecal-dashboard', __( 'Mis Clientes', 'agenda-lite' ), __( 'Mis Clientes', 'agenda-lite' ), 'read', 'litecal-clients', array( self::class, 'clients' ) );
			return;
		}
		$unread_paid    = self::unread_paid_notifications_count();
		$bookings_label = __( 'Reservas', 'agenda-lite' );
		if ( $unread_paid > 0 ) {
			$count           = (string) min( 99, $unread_paid );
			$bookings_label .= ' <span class="awaiting-mod count-' . esc_attr( $count ) . '"><span class="pending-count">' . esc_html( $count ) . '</span></span>';
		}
		add_menu_page( __( 'Agenda Lite', 'agenda-lite' ), __( 'Agenda Lite', 'agenda-lite' ), $cap, 'litecal-dashboard', array( self::class, 'dashboard' ), LITECAL_URL . 'assets/admin/ico.svg', 3 );
		remove_submenu_page( 'litecal-dashboard', 'litecal-dashboard' );
		add_submenu_page( 'litecal-dashboard', __( 'Calendario', 'agenda-lite' ), __( 'Calendario', 'agenda-lite' ), $cap, 'litecal-dashboard', array( self::class, 'dashboard' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Servicios', 'agenda-lite' ), __( 'Servicios', 'agenda-lite' ), $cap, 'litecal-events', array( self::class, 'events' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Editar servicio', 'agenda-lite' ), __( 'Editar servicio', 'agenda-lite' ), $cap, 'litecal-event', array( self::class, 'event_detail' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Profesionales', 'agenda-lite' ), __( 'Profesionales', 'agenda-lite' ), $cap, 'litecal-employees', array( self::class, 'employees' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Disponibilidad', 'agenda-lite' ), __( 'Disponibilidad', 'agenda-lite' ), $cap, 'litecal-availability', array( self::class, 'availability' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Reservas', 'agenda-lite' ), $bookings_label, $cap, 'litecal-bookings', array( self::class, 'bookings' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Clientes', 'agenda-lite' ), __( 'Clientes', 'agenda-lite' ), $cap, 'litecal-clients', array( self::class, 'clients' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Pagos', 'agenda-lite' ), __( 'Pagos', 'agenda-lite' ), $cap, 'litecal-payments', array( self::class, 'payments' ) );
		remove_submenu_page( 'litecal-dashboard', 'litecal-payments' );
		add_submenu_page( 'litecal-dashboard', __( 'Analítica', 'agenda-lite' ), __( 'Analítica', 'agenda-lite' ), $cap, 'litecal-analytics', array( self::class, 'analytics' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Integraciones', 'agenda-lite' ), __( 'Integraciones', 'agenda-lite' ), $cap, 'litecal-integrations', array( self::class, 'integrations' ) );
		add_submenu_page( 'litecal-dashboard', __( 'Ajustes', 'agenda-lite' ), __( 'Ajustes', 'agenda-lite' ), $cap, 'litecal-settings', array( self::class, 'settings' ) );
		$pro_active = function_exists( 'litecal_pro_is_active' ) && litecal_pro_is_active();
		$menu_title = $pro_active
			? '<span class="lc-pro-menu-label is-active"><i class="ri-vip-crown-line" aria-hidden="true"></i><span>' . esc_html__( 'Complemento activo', 'agenda-lite' ) . '</span></span>'
			: '<span class="lc-pro-menu-label"><i class="ri-vip-crown-line" aria-hidden="true"></i><span>' . esc_html__( 'Funciones adicionales', 'agenda-lite' ) . '</span></span>';
		add_submenu_page(
			'litecal-dashboard',
			$pro_active ? __( 'Complemento activo', 'agenda-lite' ) : __( 'Funciones adicionales', 'agenda-lite' ),
			$menu_title,
			$cap,
			'litecal-upgrade',
			array( self::class, 'upgrade' )
		);
		if ( isset( $submenu['litecal-dashboard'] ) && is_array( $submenu['litecal-dashboard'] ) ) {
			foreach ( $submenu['litecal-dashboard'] as $index => $item ) {
				$item_slug  = (string) ( $item[2] ?? '' );
				$item_label = sanitize_text_field( wp_strip_all_tags( (string) ( $item[0] ?? '' ) ) );
				if ( $item_slug === 'litecal-dashboard' && $item_label === __( 'Agenda Lite', 'agenda-lite' ) ) {
					unset( $submenu['litecal-dashboard'][ $index ] );
				}
			}
			$submenu['litecal-dashboard'] = array_values( $submenu['litecal-dashboard'] );
		}
	}

	public static function hide_internal_submenu_items() {
		if ( ! is_admin() ) {
			return;
		}
		$handle = 'litecal-admin-menu-inline';
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, '', array(), LITECAL_VERSION );
		}
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, '#toplevel_page_litecal-dashboard .wp-submenu a[href="admin.php?page=litecal-event"]{display:none !important;}.folded #adminmenu #toplevel_page_litecal-dashboard .wp-submenu .wp-submenu-head{display:none !important;}.folded #adminmenu #toplevel_page_litecal-dashboard .wp-submenu{padding-top:6px !important;}' );
	}

	public static function assets( $hook ) {
		$hook               = (string) $hook;
		$menu_remixicon_url = self::vendor_asset_url( 'remixicon/remixicon.css', '' );
		if ( self::enqueue_style_if_available( 'litecal-remixicon-menu', $menu_remixicon_url, array(), '4.9.1' ) ) {
			wp_add_inline_style(
				'litecal-remixicon-menu',
				'.lc-pro-menu-label{display:inline-flex;align-items:center;gap:6px}.lc-pro-menu-label i{font-size:14px;line-height:1;min-width:14px}.lc-pro-menu-label.is-active i{color:#c07a00}#adminmenu .wp-submenu .lc-pro-menu-label{display:inline-flex !important;align-items:center;gap:6px}#adminmenu .wp-submenu .lc-pro-menu-label i{font-size:14px;line-height:1;min-width:14px;display:inline-block;vertical-align:middle}#adminmenu .wp-submenu .lc-pro-menu-label span{display:inline-block;vertical-align:middle}'
			);
		}
		if ( in_array( (string) $hook, array( 'profile.php', 'user-edit.php' ), true ) ) {
			wp_enqueue_media();
			return;
		}
		if ( empty( $hook ) || strpos( $hook, 'litecal' ) === false ) {
			return;
		}
		$admin_css_ver = file_exists( LITECAL_PATH . 'assets/admin/admin.css' ) ? (string) filemtime( LITECAL_PATH . 'assets/admin/admin.css' ) : LITECAL_VERSION;
		$admin_js_file = file_exists( LITECAL_PATH . 'assets/admin/admin-next.js' ) ? 'assets/admin/admin-next.js' : 'assets/admin/admin.js';
		$admin_js_ver  = file_exists( LITECAL_PATH . $admin_js_file ) ? (string) filemtime( LITECAL_PATH . $admin_js_file ) : LITECAL_VERSION;

		wp_enqueue_style( 'litecal-admin', LITECAL_URL . 'assets/admin/admin.css', array(), $admin_css_ver );
		$remixicon_url = self::vendor_asset_url( 'remixicon/remixicon.css', '' );
		$notyf_css_url = self::vendor_asset_url( 'notyf/notyf.min.css', '' );
		self::enqueue_style_if_available( 'litecal-remixicon', $remixicon_url, array(), '4.9.1' );
		self::enqueue_style_if_available( 'litecal-notyf', $notyf_css_url, array(), '3.10.0' );
		wp_enqueue_script( 'jquery' );
		$notyf_js_url = self::vendor_asset_url( 'notyf/notyf.min.js', '' );
		$admin_deps   = array( 'wp-api', 'jquery' );
		if ( self::enqueue_script_if_available( 'litecal-notyf', $notyf_js_url, array(), '3.10.0', true ) ) {
			$admin_deps[] = 'litecal-notyf';
		}
		$is_table_screen     = strpos( $hook, 'litecal-bookings' ) !== false || strpos( $hook, 'litecal-payments' ) !== false || strpos( $hook, 'litecal-clients' ) !== false || strpos( $hook, 'litecal-clinical' ) !== false;
		$is_calendar_screen  = strpos( $hook, 'litecal-dashboard' ) !== false;
		$is_analytics_screen = strpos( $hook, 'litecal-analytics' ) !== false;
		$is_event_screen     = strpos( $hook, 'litecal-event' ) !== false;
		$needs_color_picker  = strpos( $hook, 'litecal-settings' ) !== false || strpos( $hook, 'litecal-appearance' ) !== false;
		$needs_media_picker  = strpos( $hook, 'litecal-employees' ) !== false || strpos( $hook, 'litecal-settings' ) !== false || $is_event_screen;
		if ( $needs_color_picker ) {
			$pickr_css = self::vendor_asset_url( 'pickr/nano.min.css', '' );
			$pickr_js  = self::vendor_asset_url( 'pickr/pickr.min.js', '' );
			self::enqueue_style_if_available( 'litecal-pickr', $pickr_css, array(), '1.9.0' );
			if ( self::enqueue_script_if_available( 'litecal-pickr', $pickr_js, array(), '1.9.0', true ) ) {
				$admin_deps[]     = 'litecal-pickr';
				$color_picker_js  = LITECAL_URL . 'assets/admin/color-picker.js';
				$color_picker_ver = file_exists( LITECAL_PATH . 'assets/admin/color-picker.js' ) ? (string) filemtime( LITECAL_PATH . 'assets/admin/color-picker.js' ) : LITECAL_VERSION;
				wp_enqueue_script( 'litecal-admin-color-picker', $color_picker_js, array( 'litecal-pickr' ), $color_picker_ver, true );
			}
		}
		if ( $is_table_screen ) {
			$grid_css = self::vendor_asset_url( 'gridjs/mermaid.min.css', '' );
			$grid_js  = self::vendor_asset_url( 'gridjs/gridjs.umd.js', '' );
			self::enqueue_style_if_available( 'litecal-gridjs', $grid_css, array(), '6.0.6' );
			if ( self::enqueue_script_if_available( 'litecal-gridjs', $grid_js, array(), '6.0.6', true ) ) {
				$admin_deps[] = 'litecal-gridjs';
			}
		}
		if ( $is_analytics_screen ) {
			$chart_js = self::vendor_asset_url( 'chartjs/chart.umd.min.js', '' );
			if ( self::enqueue_script_if_available( 'litecal-chartjs', $chart_js, array(), '4.5.1', true ) ) {
				$admin_deps[] = 'litecal-chartjs';
			}
		}
		if ( $is_calendar_screen ) {
			$iti_css_url = self::vendor_asset_url( 'intl-tel-input/intlTelInput.css', '' );
			$iti_js_url  = self::vendor_asset_url( 'intl-tel-input/intlTelInput.min.js', '' );
			self::enqueue_style_if_available( 'litecal-intl-tel-input', $iti_css_url, array(), '26.8.0' );
			if ( self::enqueue_script_if_available( 'litecal-intl-tel-input', $iti_js_url, array(), '26.8.0', true ) ) {
				$admin_deps[] = 'litecal-intl-tel-input';
			}
		}
		wp_enqueue_script( 'litecal-admin', LITECAL_URL . $admin_js_file, $admin_deps, $admin_js_ver, true );
		// El módulo de modalidad se encola desde plugin-root.php para funcionar también cuando Pro está activo.
		if ( $needs_media_picker ) {
			wp_enqueue_media();
		}

		if ( strpos( $hook, 'litecal-dashboard' ) !== false ) {
			wp_localize_script(
				'litecal-admin',
				'litecalAdmin',
				array(
					'bookings'      => array(),
					'updateUrl'     => admin_url( 'admin-post.php' ),
					'nonce'         => wp_create_nonce( 'litecal_update_booking' ),
					'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
					'calendarNonce' => wp_create_nonce( 'litecal_calendar_bookings' ),
					'timeFormat'    => self::time_format(),
				)
			);
		}

		if ( strpos( $hook, 'litecal-event' ) !== false ) {
			$schedules = get_option( 'litecal_schedules', array() );
			$summaries = array();
			$previews  = array();
			foreach ( $schedules as $sid => $schedule ) {
				$summaries[ $sid ] = self::schedule_summary( $schedule );
				$previews[ $sid ]  = self::schedule_preview_list( $schedule );
			}
			wp_localize_script( 'litecal-admin', 'litecalSchedules', $summaries );
			wp_localize_script( 'litecal-admin', 'litecalSchedulePreviews', $previews );
		}
		if ( $is_analytics_screen ) {
			wp_localize_script(
				'litecal-admin',
				'litecalAnalytics',
				array(
					'restBase' => esc_url( rest_url( 'litecal/v1/analytics' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'labels'   => array(
						'view'    => __( 'Ver reserva', 'agenda-lite' ),
						'loading' => __( 'Cargando...', 'agenda-lite' ),
						'empty'   => __( 'Sin resultados', 'agenda-lite' ),
						'error'   => __( 'Error al cargar', 'agenda-lite' ),
					),
				)
			);
		}
	}

	private static function shell_start( $active ) {
		$appearance  = get_option( 'litecal_appearance', array() );
		$accent      = $appearance['accent'] ?? '#083a53';
		$accent_text = $appearance['accent_text'] ?? '#ffffff';
		echo '<div class="wrap litecal-wrap" style="--lc-accent:' . esc_attr( $accent ) . ';--lc-accent-text:' . esc_attr( $accent_text ) . ';">';
		self::render_notice();
	}

	private static function status_label( $status, $type ) {
		$status = $status ?: '';
		if ( $type === 'payment' ) {
			$map = array(
				'paid'      => __( 'Aprobado', 'agenda-lite' ),
				'pending'   => __( 'Pendiente', 'agenda-lite' ),
				'expired'   => __( 'Cancelado', 'agenda-lite' ),
				'cancelled' => __( 'Cancelado', 'agenda-lite' ),
				'canceled'  => __( 'Cancelado', 'agenda-lite' ),
				'failed'    => __( 'Rechazado', 'agenda-lite' ),
				'rejected'  => __( 'Rechazado', 'agenda-lite' ),
				'unpaid'    => __( 'Pendiente', 'agenda-lite' ),
			);
			return $map[ $status ] ?? __( 'Pendiente', 'agenda-lite' );
		}
		$map = array(
			'pending'     => __( 'Pendiente', 'agenda-lite' ),
			'confirmed'   => __( 'Confirmado', 'agenda-lite' ),
			'cancelled'   => __( 'Cancelado', 'agenda-lite' ),
			'canceled'    => __( 'Cancelado', 'agenda-lite' ),
			'deleted'     => __( 'Eliminada', 'agenda-lite' ),
			'expired'     => __( 'Cancelada', 'agenda-lite' ),
			'rescheduled' => __( 'Reagendado', 'agenda-lite' ),
		);
		return $map[ $status ] ?? $status;
	}

	private static function attendance_status_label( $status ) {
		$status = sanitize_key( (string) $status );
		$map    = array(
			'unrecorded' => __( 'Asistencia sin registrar', 'agenda-lite' ),
			'confirmed'  => __( 'Confirmada por paciente', 'agenda-lite' ),
			'attended'   => __( 'Asistió', 'agenda-lite' ),
			'no_show'    => __( 'No asistió', 'agenda-lite' ),
		);
		return $map[ $status ] ?? $map['unrecorded'];
	}

	private static function attendance_status_class( $status ) {
		$status = sanitize_key( (string) $status );
		$map    = array(
			'confirmed' => 'is-success',
			'attended'  => 'is-success',
			'no_show'   => 'is-danger',
		);
		return $map[ $status ] ?? 'is-muted';
	}

	private static function status_class( $status, $type ) {
		$status = $status ?: '';
		if ( $type === 'payment' ) {
			$map = array(
				'paid'      => 'is-success',
				'pending'   => 'is-warning',
				'expired'   => 'is-danger',
				'cancelled' => 'is-danger',
				'canceled'  => 'is-danger',
				'failed'    => 'is-danger',
				'rejected'  => 'is-danger',
				'unpaid'    => 'is-warning',
			);
			return $map[ $status ] ?? 'is-muted';
		}
		$map = array(
			'pending'     => 'is-warning',
			'confirmed'   => 'is-success',
			'cancelled'   => 'is-danger',
			'canceled'    => 'is-danger',
			'expired'     => 'is-danger',
			'rescheduled' => 'is-muted',
		);
		return $map[ $status ] ?? 'is-muted';
	}

	private static function booking_status_dot_class( $status ) {
		$status = sanitize_key( (string) $status );
		$map    = array(
			'pending'     => 'is-pending',
			'confirmed'   => 'is-confirmed',
			'cancelled'   => 'is-cancelled',
			'canceled'    => 'is-cancelled',
			'expired'     => 'is-cancelled',
			'rescheduled' => 'is-rescheduled',
			'deleted'     => 'is-deleted',
		);
		return $map[ $status ] ?? 'is-pending';
	}

	private static function truncate_text( $value, $max = 15 ) {
		$value = (string) $value;
		if ( $value === '' || $max < 1 ) {
			return $value;
		}
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			return mb_strlen( $value, 'UTF-8' ) > $max ? mb_substr( $value, 0, $max, 'UTF-8' ) . '...' : $value;
		}
		return strlen( $value ) > $max ? substr( $value, 0, $max ) . '...' : $value;
	}

	private static function booking_has_payment_context( $booking ) {
		return ! empty( $booking->payment_provider )
			|| ! empty( $booking->payment_reference )
			|| ( (float) ( $booking->payment_amount ?? 0 ) > 0 );
	}

	private static function csv_safe( $value ) {
		$value   = (string) $value;
		$trimmed = ltrim( $value );
		if ( $trimmed !== '' && preg_match( '/^[=\+\-@]/', $trimmed ) ) {
			return "'" . $value;
		}
		return $value;
	}

	private static function payment_provider_meta( $provider ) {
		$provider = strtolower( trim( (string) $provider ) );
		$map      = array(
			'transfer'    => array(
				'label' => 'Transferencia bancaria',
				'logo'  => LITECAL_URL . 'assets/logos/banco.svg',
			),
			'onsite'      => array(
				'label' => __( 'Pago presencial', 'agenda-lite' ),
				'logo'  => '',
			),
		);
		return $map[ $provider ] ?? array(
			'label' => ucfirst( $provider ),
			'logo'  => '',
		);
	}

	private static function extract_meta_pixel_id( $value ) {
		$raw = trim( (string) $value );
		if ( $raw === '' ) {
			return '';
		}
		if ( (bool) preg_match( '/^[0-9]{6,20}$/', $raw ) ) {
			return $raw;
		}
		$decoded  = html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
		$patterns = array(
			"/fbq\\s*\\(\\s*['\"]init['\"]\\s*,\\s*['\"]?([0-9]{6,20})['\"]?\\s*\\)/i",
			'/[?&]id=([0-9]{6,20})(?:&|$)/i',
		);
		foreach ( $patterns as $pattern ) {
			if ( (bool) preg_match( $pattern, $decoded, $m ) && ! empty( $m[1] ) ) {
				return (string) $m[1];
			}
		}
		return '';
	}

	private static function shell_end() {
		echo '</div>';
	}

	private static function unread_paid_notifications_count() {
		global $wpdb;
		$table   = $wpdb->prefix . 'litecal_bookings';
		$seen_at = (string) get_option( 'litecal_paid_notifications_seen_at', '' );
		if ( $seen_at !== '' ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from trusted $wpdb->prefix and value placeholder is prepared.
			$sql = $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
	                 WHERE status <> 'deleted'
	                   AND payment_status = 'paid'
                   AND COALESCE(NULLIF(payment_received_at, '0000-00-00 00:00:00'), updated_at, created_at) > %s",
				$seen_at
			);
		} else {
			$sql = "SELECT COUNT(*) FROM {$table} WHERE status <> 'deleted' AND payment_status = 'paid'";
		}
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return max( 0, $count );
	}

	private static function time_format() {
		$settings = get_option( 'litecal_settings', array() );
		$format   = $settings['time_format'] ?? '12h';
		return in_array( $format, array( '12h', '24h' ), true ) ? $format : '12h';
	}

	private static function format_datetime( $datetime ) {
		if ( empty( $datetime ) ) {
			return '-';
		}
		$format = self::time_format() === '24h' ? 'Y-m-d H:i' : 'Y-m-d g:ia';
		try {
			$tz = wp_timezone();
			$dt = new \DateTime( $datetime, $tz );
			return $dt->format( $format );
		} catch ( \Exception $e ) {
			$ts = strtotime( $datetime );
			if ( ! $ts ) {
				return $datetime;
			}
			return wp_date( $format, $ts );
		}
	}

	private static function format_date_short( $datetime ) {
		if ( empty( $datetime ) ) {
			return '-';
		}
		try {
			$tz    = wp_timezone();
			$dt    = new \DateTime( $datetime, $tz );
			$label = wp_date( 'd M', $dt->getTimestamp(), $tz );
			$label = str_replace( '.', '', $label );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
		} catch ( \Exception $e ) {
			$ts = strtotime( $datetime );
			if ( ! $ts ) {
				return '-';
			}
			$label = wp_date( 'd M', $ts );
			$label = str_replace( '.', '', $label );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
		}
	}

	private static function format_time_short( $datetime ) {
		if ( empty( $datetime ) ) {
			return '-';
		}
		$format = self::time_format() === '24h' ? 'H:i' : 'g:ia';
		try {
			$tz = wp_timezone();
			$dt = new \DateTime( $datetime, $tz );
			return $dt->format( $format );
		} catch ( \Exception $e ) {
			$ts = strtotime( $datetime );
			return $ts ? wp_date( $format, $ts ) : '-';
		}
	}

	private static function time_now_in_tz( $tz ) {
		$format = self::time_format() === '24h' ? 'H:i' : 'g:ia';
		if ( $tz ) {
			try {
				$dt = new \DateTime( 'now', new \DateTimeZone( $tz ) );
				return $dt->format( $format );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		$offset = get_option( 'gmt_offset', 0 );
		if ( $offset ) {
			$seconds   = (int) round( $offset * HOUR_IN_SECONDS );
			$sign      = $seconds >= 0 ? '+' : '-';
			$seconds   = abs( $seconds );
			$hours     = floor( $seconds / 3600 );
			$mins      = floor( ( $seconds % 3600 ) / 60 );
			$tz_offset = sprintf( '%s%02d:%02d', $sign, $hours, $mins );
			try {
				$dt = new \DateTime( 'now', new \DateTimeZone( $tz_offset ) );
				return $dt->format( $format );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		return wp_date( $format );
	}
}

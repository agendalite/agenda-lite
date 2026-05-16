<?php
/**
 * Business screens extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Bookings;
use LiteCal\Core\Employees;
use LiteCal\Core\Events;
use LiteCal\Core\Helpers;

trait AdminBusinessScreensTrait {
	public static function clients() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$staff_limited = ! self::can_manage() && self::is_booking_manager_user();
		$view          = sanitize_key( (string) ( $_GET['view'] ?? '' ) );
		$is_trash_view = $view === 'trash';
		$search        = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$status_filter = sanitize_key( (string) ( $_GET['status'] ?? '' ) );
		if ( ! in_array( $status_filter, array( '', 'blocked_any', 'blocked_preventive', 'blocked_manual' ), true ) ) {
			$status_filter = '';
		}
		if ( $is_trash_view ) {
			$status_filter = '';
		}
		$per_page = absint( wp_unslash( $_GET['per_page'] ?? 10 ) );
		if ( ! in_array( $per_page, array( 10, 25, 50 ), true ) ) {
			$per_page = 10;
		}
		$clinical_column_enabled = class_exists( '\LiteCal\Modules\Clinical\ClinicalModule' )
			&& method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'integration_enabled' )
			&& \LiteCal\Modules\Clinical\ClinicalModule::integration_enabled()
			&& method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'can_access_patient_workspace' )
			&& \LiteCal\Modules\Clinical\ClinicalModule::can_access_patient_workspace();
		self::shell_start( 'clients' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-header-row">';
		echo '<div><h1>' . esc_html__( 'Clientes', 'agenda-lite' ) . '</h1><p class="description">' . esc_html__( 'Consulta historial, estado de bloqueo y actividad de cada cliente en un solo lugar.', 'agenda-lite' ) . '</p></div>';
		echo '<div class="lc-header-actions"></div>';
		echo '</div>';
		echo '<div class="lc-panel">';
		echo '<div class="lc-table-toolbar">';
		echo '<div class="lc-table-left">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-table-bulk" data-lc-bulk-form>';
		wp_nonce_field( 'litecal_bulk_update_clients' );
		echo '<input type="hidden" name="action" value="litecal_bulk_update_clients" />';
		echo '<input type="hidden" name="ids" value="" data-lc-bulk-ids />';
		echo '<input type="hidden" name="redirect" value="clients" />';
		echo '<input type="hidden" name="redirect_view" value="' . esc_attr( $is_trash_view ? 'trash' : '' ) . '" />';
		echo '<select name="bulk_status" class="lc-bookings-select lc-bookings-select--bulk lc-select-compact">';
		echo '<option value="">' . esc_html__( 'Acciones en lote', 'agenda-lite' ) . '</option>';
		if ( $is_trash_view ) {
			if ( ! $staff_limited ) {
				echo '<option value="restore">' . esc_html__( 'Restaurar seleccionados', 'agenda-lite' ) . '</option>';
				echo '<option value="delete_permanent">' . esc_html__( 'Eliminar permanentemente', 'agenda-lite' ) . '</option>';
			}
		} elseif ( ! $staff_limited ) {
			echo '<option value="delete">' . esc_html__( 'Mover seleccionados a papelera', 'agenda-lite' ) . '</option>';
		}
		echo '</select>';
		echo '<button class="button">' . esc_html__( 'Aplicar', 'agenda-lite' ) . '</button>';
		echo '</form>';
		echo '<input type="text" class="lc-grid-search" data-lc-grid-search placeholder="' . esc_attr__( 'Buscar por nombre, apellido, correo o teléfono', 'agenda-lite' ) . '" value="' . esc_attr( $search ) . '" />';
		if ( $is_trash_view ) {
			echo '<input type="hidden" value="" data-lc-grid-status />';
		} else {
			echo '<select class="lc-select-compact" data-lc-grid-status>';
			echo '<option value="" ' . selected( $status_filter, '', false ) . '>' . esc_html__( 'Todos los clientes', 'agenda-lite' ) . '</option>';
			echo '<option value="blocked_any" ' . selected( $status_filter, 'blocked_any', false ) . '>' . esc_html__( 'Con cualquier bloqueo', 'agenda-lite' ) . '</option>';
			echo '<option value="blocked_preventive" ' . selected( $status_filter, 'blocked_preventive', false ) . '>' . esc_html__( 'Con bloqueo temporal', 'agenda-lite' ) . '</option>';
			echo '<option value="blocked_manual" ' . selected( $status_filter, 'blocked_manual', false ) . '>' . esc_html__( 'Con bloqueo manual', 'agenda-lite' ) . '</option>';
			echo '</select>';
		}
		echo '<select class="lc-select-compact" data-lc-grid-page-size>';
		foreach ( array( 10, 25, 50, 100 ) as $opt ) {
			echo '<option value="' . esc_attr( $opt ) . '" ' . selected( (int) $per_page, (int) $opt, false ) . '>' . esc_html( $opt ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
		echo '<div class="lc-table-actions">';
		if ( $is_trash_view ) {
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'clients' ) ) . '">' . esc_html__( 'Volver a clientes', 'agenda-lite' ) . '</a>';
			if ( ! $staff_limited ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-confirm-delete data-lc-confirm-title="' . esc_attr__( '¿Vaciar papelera de clientes?', 'agenda-lite' ) . '" data-lc-confirm-text="' . esc_attr__( 'Los clientes en papelera se eliminarán permanentemente del historial de clientes y sus reservas futuras activas se cancelarán para liberar agenda.', 'agenda-lite' ) . '" data-lc-confirm-yes="' . esc_attr__( 'Vaciar papelera', 'agenda-lite' ) . '" data-lc-confirm-class="button button-link-delete">';
				wp_nonce_field( 'litecal_empty_clients_trash' );
				echo '<input type="hidden" name="action" value="litecal_empty_clients_trash" />';
				echo '<button type="submit" class="button button-link-delete">' . esc_html__( 'Vaciar papelera', 'agenda-lite' ) . '</button>';
				echo '</form>';
			}
		} else {
			if ( ! $staff_limited ) {
				$duplicates_url = add_query_arg(
					array(
						'action' => 'litecal_customer_duplicates',
						'nonce'  => wp_create_nonce( 'litecal_customer_duplicates' ),
					),
					admin_url( 'admin-ajax.php' )
				);
				echo '<button type="button" class="button" data-lc-customer-duplicates="' . esc_attr( $duplicates_url ) . '">' . esc_html__( 'Posibles duplicados', 'agenda-lite' ) . '</button>';
			}
			echo '<a class="button" href="' . esc_url(
				add_query_arg(
					array(
						'page' => 'litecal-clients',
						'view' => 'trash',
					),
					admin_url( 'admin.php' )
				)
			) . '">' . esc_html__( 'Ver papelera', 'agenda-lite' ) . '</a>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'litecal_export_clients' );
		echo '<input type="hidden" name="action" value="litecal_export_clients" />';
		if ( $is_trash_view ) {
			echo '<input type="hidden" name="view" value="trash" />';
		}
		echo '<input type="hidden" name="status" value="' . esc_attr( $status_filter ) . '" data-lc-grid-export-status />';
		echo '<button class="button">' . esc_html__( 'Exportar CSV', 'agenda-lite' ) . '</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';
		echo '<div class="lc-gridjs-wrap">';
		echo '<div class="lc-gridjs" data-lc-gridjs="customers" data-lc-grid-view="' . esc_attr( $is_trash_view ? 'trash' : 'active' ) . '" data-lc-grid-staff-limited="' . ( $staff_limited ? '1' : '0' ) . '" data-lc-grid-clinical="' . ( $clinical_column_enabled ? '1' : '0' ) . '" data-lc-grid-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-lc-grid-action="litecal_grid_clients" data-lc-grid-nonce="' . esc_attr( wp_create_nonce( 'litecal_grid_clients' ) ) . '" data-lc-grid-page-size="' . esc_attr( $per_page ) . '"></div>';
		echo '</div>';
		if ( ! $staff_limited ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-delete-form>';
			wp_nonce_field( 'litecal_bulk_update_clients' );
			echo '<input type="hidden" name="action" value="litecal_bulk_update_clients" />';
			echo '<input type="hidden" name="redirect" value="clients" />';
			echo '<input type="hidden" name="redirect_view" value="' . esc_attr( $is_trash_view ? 'trash' : '' ) . '" />';
			echo '<input type="hidden" name="bulk_status" value="delete" />';
			echo '<input type="hidden" name="ids" value="" data-lc-delete-ids />';
			echo '</form>';
		}
		echo '<div class="lc-modal" data-lc-modal hidden>';
		echo '<div class="lc-modal-backdrop" data-lc-modal-close></div>';
		echo '<div class="lc-modal-card">';
		echo '<div class="lc-modal-header"><strong data-lc-modal-title>' . esc_html__( 'Historial del cliente', 'agenda-lite' ) . '</strong><button type="button" data-lc-modal-close>×</button></div>';
		echo '<div class="lc-modal-body" data-lc-modal-body></div>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		self::shell_end();
	}

	public static function bookings() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$staff_limited = ! self::can_manage() && self::is_booking_manager_user();
		$view          = sanitize_key( (string) ( $_GET['view'] ?? '' ) );
		$is_trash_view = $view === 'trash';
		$search        = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$status_filter = sanitize_text_field( wp_unslash( $_GET['status'] ?? '' ) );
		if ( $is_trash_view && $status_filter === '' ) {
			$status_filter = 'deleted';
		}
		if ( $status_filter === 'expired' ) {
			$status_filter = 'cancelled';
		}
		$per_page = absint( wp_unslash( $_GET['per_page'] ?? 10 ) );
		if ( ! in_array( $per_page, array( 10, 25, 50 ), true ) ) {
			$per_page = 10;
		}
		self::shell_start( 'bookings' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-header-row">';
		echo '<div><h1>' . esc_html__( 'Reservas', 'agenda-lite' ) . '</h1><p class="description">' . esc_html__( 'Gestiona, confirma, cancela o reagenda reservas y exporta la información que necesites.', 'agenda-lite' ) . '</p></div>';
		echo '<div class="lc-header-actions"></div>';
		echo '</div>';
		echo '<div class="lc-panel">';
		echo '<div class="lc-table-toolbar">';
		echo '<div class="lc-table-left">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-table-bulk" data-lc-bulk-form>';
		wp_nonce_field( 'litecal_bulk_update_bookings' );
		echo '<input type="hidden" name="action" value="litecal_bulk_update_bookings" />';
		echo '<input type="hidden" name="ids" value="" data-lc-bulk-ids />';
		echo '<input type="hidden" name="redirect_view" value="' . esc_attr( $is_trash_view ? 'trash' : '' ) . '" />';
		echo '<select name="bulk_status" class="lc-bookings-select lc-bookings-select--bulk lc-select-compact">';
		echo '<option value="">' . esc_html__( 'Acciones en lote', 'agenda-lite' ) . '</option>';
		if ( $is_trash_view ) {
			if ( ! $staff_limited ) {
				echo '<option value="restore">' . esc_html__( 'Restaurar seleccionados', 'agenda-lite' ) . '</option>';
				echo '<option value="delete_permanent">' . esc_html__( 'Eliminar permanentemente', 'agenda-lite' ) . '</option>';
			}
		} else {
			foreach ( array( 'pending', 'confirmed', 'cancelled' ) as $status ) {
				/* translators: %s: booking status label. */
				echo '<option value="' . esc_attr( $status ) . '">' . sprintf( esc_html__( 'Cambiar reserva a %s', 'agenda-lite' ), esc_html( self::status_label( $status, 'booking' ) ) ) . '</option>';
			}
			if ( ! $staff_limited ) {
				echo '<option value="payment_approved">' . esc_html__( 'Marcar pago como aprobado', 'agenda-lite' ) . '</option>';
				echo '<option value="payment_pending">' . esc_html__( 'Marcar pago como pendiente', 'agenda-lite' ) . '</option>';
				echo '<option value="payment_rejected">' . esc_html__( 'Marcar pago como rechazado', 'agenda-lite' ) . '</option>';
			}
			if ( ! $staff_limited ) {
				echo '<option value="delete">' . esc_html__( 'Mover seleccionados a papelera', 'agenda-lite' ) . '</option>';
			}
		}
		echo '</select>';
		echo '<button class="button">' . esc_html__( 'Aplicar', 'agenda-lite' ) . '</button>';
		echo '</form>';
		if ( $is_trash_view ) {
			echo '<input type="hidden" value="deleted" data-lc-grid-status />';
		} else {
			echo '<label class="screen-reader-text" for="lc-bookings-status-filter">' . esc_html__( 'Filtrar por estado', 'agenda-lite' ) . '</label>';
			echo '<select id="lc-bookings-status-filter" name="status" class="lc-bookings-select lc-bookings-select--filter lc-select-compact" data-lc-grid-status>';
			$booking_statuses = array(
				''            => 'Todos los estados',
				'pending'     => 'Pendiente',
				'confirmed'   => 'Confirmado',
				'cancelled'   => 'Cancelado',
				'rescheduled' => 'Reagendado',
			);
			foreach ( $booking_statuses as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( $status_filter, $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		}
		echo '<input type="text" class="lc-grid-search" data-lc-grid-search placeholder="' . esc_attr__( 'Buscar por cliente, email, servicio o referencia', 'agenda-lite' ) . '" value="' . esc_attr( $search ) . '" />';
		echo '<select class="lc-select-compact" data-lc-grid-page-size>';
		foreach ( array( 10, 25, 50, 100 ) as $opt ) {
			echo '<option value="' . esc_attr( $opt ) . '" ' . selected( (int) $per_page, (int) $opt, false ) . '>' . esc_html( $opt ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
		echo '<div class="lc-table-actions">';
		if ( $is_trash_view ) {
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'bookings' ) ) . '">' . esc_html__( 'Volver a reservas', 'agenda-lite' ) . '</a>';
			if ( ! $staff_limited ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-confirm-delete data-lc-confirm-title="' . esc_attr__( '¿Vaciar papelera?', 'agenda-lite' ) . '" data-lc-confirm-text="' . esc_attr__( 'Se eliminarán permanentemente todas las reservas en papelera. Esta acción no se puede deshacer.', 'agenda-lite' ) . '" data-lc-confirm-yes="' . esc_attr__( 'Vaciar papelera', 'agenda-lite' ) . '" data-lc-confirm-class="button button-link-delete">';
				wp_nonce_field( 'litecal_empty_bookings_trash' );
				echo '<input type="hidden" name="action" value="litecal_empty_bookings_trash" />';
				echo '<button type="submit" class="button button-link-delete">' . esc_html__( 'Vaciar papelera', 'agenda-lite' ) . '</button>';
				echo '</form>';
			}
		} else {
			echo '<a class="button" href="' . esc_url(
				add_query_arg(
					array(
						'page' => 'litecal-bookings',
						'view' => 'trash',
					),
					admin_url( 'admin.php' )
				)
			) . '">' . esc_html__( 'Ver papelera', 'agenda-lite' ) . '</a>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'litecal_export_bookings' );
		echo '<input type="hidden" name="action" value="litecal_export_bookings" />';
		if ( $is_trash_view ) {
			echo '<input type="hidden" name="include_deleted" value="1" />';
		}
		echo '<button class="button">' . esc_html__( 'Exportar CSV', 'agenda-lite' ) . '</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';
		echo '<div class="lc-gridjs-wrap">';
		echo '<div class="lc-gridjs" data-lc-gridjs="bookings" data-lc-grid-view="' . esc_attr( $is_trash_view ? 'trash' : 'active' ) . '" data-lc-grid-staff-limited="' . ( $staff_limited ? '1' : '0' ) . '" data-lc-grid-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-lc-grid-action="litecal_grid_bookings" data-lc-grid-nonce="' . esc_attr( wp_create_nonce( 'litecal_grid_bookings' ) ) . '" data-lc-grid-page-size="' . esc_attr( $per_page ) . '"></div>';
		echo '</div>';
		if ( ! $staff_limited ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-delete-form>';
			wp_nonce_field( 'litecal_delete_bookings' );
			echo '<input type="hidden" name="action" value="litecal_delete_bookings" />';
			echo '<input type="hidden" name="redirect" value="bookings" />';
			echo '<input type="hidden" name="redirect_view" value="' . esc_attr( $is_trash_view ? 'trash' : '' ) . '" />';
			echo '<input type="hidden" name="ids" value="" data-lc-delete-ids />';
			echo '</form>';
		}
		echo '<div class="lc-modal" data-lc-modal hidden>';
		echo '<div class="lc-modal-backdrop" data-lc-modal-close></div>';
		echo '<div class="lc-modal-card">';
		echo '<div class="lc-modal-header"><strong data-lc-modal-title>' . esc_html__( 'Detalle de la reserva', 'agenda-lite' ) . '</strong><button type="button" data-lc-modal-close>×</button></div>';
		echo '<div class="lc-modal-body" data-lc-modal-body></div>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		self::shell_end();
	}

	public static function payments() {
		wp_safe_redirect( Helpers::admin_url( 'bookings' ) );
		exit;
	}

	public static function analytics() {
		self::shell_start( 'analytics' );
		$events    = Events::all();
		$employees = Employees::all_booking_managers( true );
		echo '<div class="lc-admin lc-analytics-page" data-lc-analytics-root>';
		echo '<div class="lc-header-row">';
		echo '<div><h1>' . esc_html__( 'Analítica', 'agenda-lite' ) . '</h1><p class="description">' . esc_html__( 'Visualiza métricas clave de reservas e ingresos con filtros por período, servicio y profesional.', 'agenda-lite' ) . '</p></div>';
		echo '<div class="lc-header-actions"></div>';
		echo '</div>';

		echo '<div class="lc-card">';
		echo '<div class="lc-table-toolbar lc-analytics-filters">';
		echo '<div class="lc-table-left">';
		echo '<select class="lc-select-compact" data-lc-an-filter="preset">';
		echo '<option value="today">' . esc_html__( 'Hoy', 'agenda-lite' ) . '</option>';
		echo '<option value="last7">' . esc_html__( 'Últimos 7 días', 'agenda-lite' ) . '</option>';
		echo '<option value="last30">' . esc_html__( 'Últimos 30 días', 'agenda-lite' ) . '</option>';
		echo '<option value="this_month" selected>' . esc_html__( 'Este mes', 'agenda-lite' ) . '</option>';
		echo '<option value="this_year">' . esc_html__( 'Este año', 'agenda-lite' ) . '</option>';
		echo '<option value="prev_month">' . esc_html__( 'Mes anterior', 'agenda-lite' ) . '</option>';
		echo '<option value="custom">' . esc_html__( 'Personalizado', 'agenda-lite' ) . '</option>';
		echo '</select>';
		echo '<div class="lc-an-custom-range" data-lc-an-custom-range hidden>';
		echo '<input type="date" class="lc-select-compact" data-lc-an-filter="date_from" />';
		echo '<input type="date" class="lc-select-compact" data-lc-an-filter="date_to" />';
		echo '</div>';
		echo '<select class="lc-select-compact" data-lc-an-filter="group_by">';
		echo '<option value="day">' . esc_html__( 'Día', 'agenda-lite' ) . '</option>';
		echo '<option value="week">' . esc_html__( 'Semana', 'agenda-lite' ) . '</option>';
		echo '<option value="month">' . esc_html__( 'Mes', 'agenda-lite' ) . '</option>';
		echo '<option value="year">' . esc_html__( 'Año', 'agenda-lite' ) . '</option>';
		echo '</select>';
		echo '<select class="lc-select-compact" data-lc-an-filter="event_id">';
		echo '<option value="0">' . esc_html__( 'Servicio: todos', 'agenda-lite' ) . '</option>';
		foreach ( (array) $events as $event ) {
			echo '<option value="' . esc_attr( (int) $event->id ) . '">' . esc_html( $event->title ) . '</option>';
		}
		echo '</select>';
		echo '<select class="lc-select-compact" data-lc-an-filter="employee_id">';
		echo '<option value="0">' . esc_html__( 'Profesional: todos', 'agenda-lite' ) . '</option>';
		foreach ( (array) $employees as $employee ) {
			echo '<option value="' . esc_attr( (int) $employee->id ) . '">' . esc_html( $employee->name ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
		echo '<div class="lc-table-actions">';
		echo '<button type="button" class="button" data-lc-an-refresh>' . esc_html__( 'Actualizar ahora', 'agenda-lite' ) . '</button>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-an-export-form>';
		wp_nonce_field( 'litecal_export_analytics' );
		echo '<input type="hidden" name="action" value="litecal_export_analytics" />';
		foreach ( array( 'date_from', 'date_to', 'group_by', 'event_id', 'employee_id', 'booking_status', 'payment_status', 'payment_provider' ) as $field ) {
			echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="" data-lc-an-export="' . esc_attr( $field ) . '" />';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Exportar CSV', 'agenda-lite' ) . '</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';
		echo '</div>';

		echo '<div class="lc-analytics-kpi-grid">';
		$bookings_base_url        = Helpers::admin_url( 'bookings' );
		$bookings_confirmed_url   = add_query_arg( array( 'status' => 'confirmed' ), $bookings_base_url );
		$bookings_rescheduled_url = add_query_arg( array( 'status' => 'rescheduled' ), $bookings_base_url );
		$bookings_pending_url     = add_query_arg( array( 'status' => 'pending' ), $bookings_base_url );
		$bookings_cancelled_url   = add_query_arg( array( 'status' => 'cancelled' ), $bookings_base_url );
		$trash_url                = add_query_arg(
			array(
				'page' => 'litecal-bookings',
				'view' => 'trash',
			),
			admin_url( 'admin.php' )
		);
		$kpis                     = array(
			array(
				'key'   => 'total',
				'label' => __( 'Reservas totales', 'agenda-lite' ),
				'url'   => $bookings_base_url,
			),
			array(
				'key'   => 'confirmed',
				'label' => __( 'Confirmadas', 'agenda-lite' ),
				'url'   => $bookings_confirmed_url,
			),
			array(
				'key'   => 'rescheduled',
				'label' => __( 'Reagendadas', 'agenda-lite' ),
				'url'   => $bookings_rescheduled_url,
			),
			array(
				'key'   => 'pending',
				'label' => __( 'Pendientes', 'agenda-lite' ),
				'url'   => $bookings_pending_url,
			),
			array(
				'key'   => 'cancelled',
				'label' => __( 'Canceladas', 'agenda-lite' ),
				'url'   => $bookings_cancelled_url,
			),
			array(
				'key'   => 'trashed',
				'label' => __( 'En papelera', 'agenda-lite' ),
				'url'   => $trash_url,
			),
			array(
				'key'   => 'revenue',
				'label' => __( 'Ingresos', 'agenda-lite' ),
			),
			array(
				'key'   => 'ticket_avg',
				'label' => __( 'Ticket promedio', 'agenda-lite' ),
			),
		);
		foreach ( $kpis as $kpi ) {
			$url = isset( $kpi['url'] ) ? (string) $kpi['url'] : '';
			if ( $url !== '' ) {
				echo '<a class="lc-card lc-analytics-kpi-card lc-analytics-kpi-card--link" href="' . esc_url( $url ) . '">';
			} else {
				echo '<div class="lc-card lc-analytics-kpi-card">';
			}
			echo '<div class="lc-analytics-kpi-label">' . esc_html( $kpi['label'] ) . '</div>';
			echo '<div class="lc-analytics-kpi-value" data-lc-an-kpi="' . esc_attr( $kpi['key'] ) . '">0</div>';
			echo $url !== '' ? '</a>' : '</div>';
		}
		echo '</div>';

		echo '<div class="lc-analytics-chart-grid">';
		echo '<div class="lc-card">';
		echo '<div class="lc-analytics-chart-title">' . esc_html__( 'Reservas por fecha de cita', 'agenda-lite' ) . '</div>';
		echo '<div class="lc-analytics-chart-wrap">';
		echo '<div class="lc-analytics-chart-state" data-lc-an-chart-state="bookings"></div>';
		echo '<canvas class="lc-analytics-chart" data-lc-an-chart="bookings"></canvas>';
		echo '</div>';
		echo '</div>';
		echo '<div class="lc-card">';
		echo '<div class="lc-analytics-chart-title">' . esc_html__( 'Ingresos por fecha de pago', 'agenda-lite' ) . '</div>';
		echo '<div class="lc-analytics-chart-wrap">';
		echo '<div class="lc-analytics-chart-state" data-lc-an-chart-state="revenue"></div>';
		echo '<canvas class="lc-analytics-chart" data-lc-an-chart="revenue"></canvas>';
		echo '</div>';
		echo '</div>';
		echo '</div>';

		echo '</div>';
		self::shell_end();
	}
}

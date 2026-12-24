<?php
namespace AutoDealership\Admin;

use AutoDealership\Database\Schema;
use AutoDealership\Security\BranchScope;
use AutoDealership\Pricing\QuoteHistory;
use AutoDealership\Pricing\Money;

defined( 'ABSPATH' ) || exit;

/** Customer timeline exposes only individually authorized records and finance sections. */
final class CustomerWorkspacePage {
	private static function text( string $ar, string $en ): string { return \AutoDealership\Core\ProductSetup::t( $ar, $en ); }
	private static function owner_names( array $results ): array {
		$ids = array();
		foreach ( $results as $rows ) { foreach ( $rows as $row ) { if ( ! empty( $row['owner_user_id'] ) ) { $ids[] = absint( $row['owner_user_id'] ); } } }
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) { return array(); }
		$names = array();
		foreach ( get_users( array( 'include'=>$ids, 'fields'=>array( 'ID','display_name','user_login' ), 'number'=>count( $ids ) ) ) as $user ) {
			$names[(int) $user->ID] = $user->display_name ?: $user->user_login;
		}
		return $names;
	}
	private static function date_value( string $field, $value ): string {
		if ( '' === (string) $value ) { return '—'; }
		if ( 'valid_until' === $field ) { return (string) $value . ' (' . wp_timezone_string() . ')'; }
		try {
			$date = new \DateTimeImmutable( (string) $value, new \DateTimeZone( 'UTC' ) );
			return wp_date( 'Y-m-d H:i T', $date->getTimestamp() );
		} catch ( \Exception $error ) {
			return (string) $value;
		}
	}
	private static function value( string $field, $value, array $owner_names ): string {
		if ( 'owner_user_id' === $field ) { return $owner_names[(int) $value] ?? self::text( 'غير مسند', 'Unassigned' ); }
		if ( in_array( $field, array( 'status','stage','deposit_refund_status' ), true ) ) { return \AutoDealership\Core\Localization::label( (string) $value ); }
		if ( str_ends_with( $field, '_at' ) || in_array( $field, array( 'delivered_at','expires_at' ), true ) ) { return self::date_value( $field, $value ); }
		if ( str_ends_with( $field, 'amount' ) ) { return Money::display( $value ); }
		return (string) $value;
	}
	private static function scope( string $alias, string $branch ): array {
		list( $sql, $args ) = BranchScope::predicate( $branch );
		if ( ! BranchScope::is_global() && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'adc_view_finance' ) ) { $sql .= ' AND ' . $alias . '.owner_user_id=%d'; $args[] = get_current_user_id(); }
		return array( $sql, $args );
	}
	public static function boot(): void {
		add_action( 'admin_menu', static function (): void { if ( QuoteHistory::can_read() ) { $hook = add_submenu_page( 'adc-quotes', self::text( 'ملف العميل', 'Customer workspace' ), self::text( 'ملف العميل', 'Customer workspace' ), 'read', 'adc-customer-workspace', array( self::class, 'render' ) ); if ( $hook ) { add_action( 'load-' . $hook, array( self::class, 'validate_request' ) ); } } } );
	}
	/** Data prepared by the admin load hook, consumed once by render. */
	private static ?array $prepared = null;
	private static function request_key(): string {
		return serialize( array( get_current_user_id(), wp_get_current_user()->allcaps, BranchScope::is_global(), BranchScope::assigned_branches(), $_GET ) );
	}
	private static function sections(): array {
		$sections = array(
			'leads'=>array( self::text( 'الفرص والمتابعات', 'Leads and follow-ups' ), 'l', 'l.branch_id', 'SELECT l.id,l.stage status,l.next_action_at,l.created_at,l.owner_user_id FROM ' . Schema::table( 'leads' ) . ' l WHERE l.customer_id=%d', 'l' ),
			'quotations'=>array( self::text( 'عروض الأسعار', 'Quotations' ), 'q', 'q.branch_id', 'SELECT q.id,q.quote_number,q.status,q.final_amount,q.valid_until,q.owner_user_id FROM ' . Schema::table( 'quotations' ) . ' q WHERE q.customer_id=%d', 'q' ),
			'reservations'=>array( self::text( 'الحجوزات', 'Reservations' ), 'r', 'r.branch_id', 'SELECT r.id,r.status,r.expires_at,r.deposit_required_amount,r.deposit_amount,r.deposit_refund_status,r.owner_user_id FROM ' . Schema::table( 'reservations' ) . ' r WHERE r.customer_id=%d', 'r' ),
			'sales'=>array( self::text( 'المبيعات', 'Sales' ), 's', 'v.branch_id', 'SELECT s.id,s.quotation_id,s.status,s.created_at,s.owner_user_id FROM ' . Schema::table( 'sales' ) . ' s INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=s.vehicle_id WHERE s.customer_id=%d', 's' ),
			'deliveries'=>array( self::text( 'التسليم', 'Delivery' ), 's', 'v.branch_id', 'SELECT d.id,d.status,d.delivered_at,s.owner_user_id FROM ' . Schema::table( 'deliveries' ) . ' d INNER JOIN ' . Schema::table( 'sales' ) . ' s ON s.id=d.sale_id INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=s.vehicle_id WHERE s.customer_id=%d', 'd' ),
		);
		if ( current_user_can( 'adc_view_finance' ) ) { $sections['payments'] = array( self::text( 'المدفوعات', 'Payments' ), 's', 'v.branch_id', 'SELECT p.id,p.amount,p.status,p.reference,p.created_at,s.owner_user_id FROM ' . Schema::table( 'payment_confirmations' ) . ' p INNER JOIN ' . Schema::table( 'sales' ) . ' s ON s.id=p.sale_id INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=s.vehicle_id WHERE s.customer_id=%d', 'p' ); }
		return $sections;
	}
	/** Reject inaccessible records before WordPress emits its administration header. */
	public static function validate_request(): void {
		if ( ! QuoteHistory::can_read() ) { wp_die( 'Forbidden', '', array( 'response'=>403 ) ); }
		global $wpdb;
		$id = absint( $_GET['customer_id'] ?? 0 );
		self::$prepared = null;
		if ( ! $id ) { return; }
		$sections = self::sections();

		$results = array(); $visible = false; $pagination = array();
		foreach ( $sections as $key => $section ) {
			if ( 'leads' === $key && ! current_user_can( 'adc_view_own_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { continue; }
			list( $scope, $args ) = self::scope( $section[1], $section[2] );
			$base_sql = $section[3] . ' AND ' . $scope;
			$total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM (' . $base_sql . ') customer_section',array_merge(array($id),$args)));
			if($wpdb->last_error){wp_die('Unable to load customer records','',array('response'=>500));}
			$pages = max(1,(int)ceil($total/50));
			$page = min($pages,max(1,absint($_GET[$key.'_paged']??1)));
			$pagination[$key] = array('page'=>$page,'pages'=>$pages,'total'=>$total);
			$results[$key] = $wpdb->get_results( $wpdb->prepare( $base_sql . ' ORDER BY ' . $section[4] . '.id DESC LIMIT 50 OFFSET %d', array_merge( array( $id ), $args, array(($page-1)*50) ) ), ARRAY_A ) ?: array();
			if ( $wpdb->last_error ) { wp_die( 'Unable to load customer records', '', array( 'response'=>500 ) ); }
			$visible = $visible || (bool) $results[$key];
		}
		if ( ! $visible ) { wp_die( 'Customer unavailable', '', array( 'response'=>404 ) ); }
		self::$prepared = array( self::request_key(), $results, $pagination );
	}
	public static function render(): void {
		if ( ! QuoteHistory::can_read() ) { wp_die( 'Forbidden', '', array( 'response'=>403 ) ); }
		global $wpdb;
		$id = absint( $_GET['customer_id'] ?? 0 );
		$sections = self::sections();
		if ( $id ) {
			if ( ! self::$prepared || self::$prepared[0] !== self::request_key() ) { self::validate_request(); }
			list( , $results, $pagination ) = self::$prepared;
			self::$prepared = null;
		}
		echo '<div class="wrap"><h1>' . esc_html( self::text( 'ملف العميل', 'Customer workspace' ) ) . '</h1>';

		if ( ! $id ) {
			$source = current_user_can( 'adc_view_own_leads' ) || current_user_can( 'adc_view_branch_leads' ) || current_user_can( 'manage_options' ) ? 'leads' : 'quotations';
			list( $scope, $args ) = self::scope( 'l', 'l.branch_id' );
			$sql = 'SELECT DISTINCT c.id,c.full_name FROM ' . Schema::table( 'customers' ) . ' c INNER JOIN ' . Schema::table( $source ) . ' l ON l.customer_id=c.id WHERE ' . $scope . ' ORDER BY c.id DESC LIMIT 100';
			$page = QueueTable::fetch( $sql, $args, array( 'c.full_name' ) ); QueueTable::controls( 'adc-customer-workspace' );
			foreach ( $page['rows'] as $c ) { echo '<p><a href="' . esc_url( add_query_arg( array( 'page'=>'adc-customer-workspace', 'customer_id'=>$c['id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $c['full_name'] ) . '</a></p>'; }
			QueueTable::footer( $page, 'adc-customer-workspace' ); echo '</div>'; return;
		}
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT full_name FROM ' . Schema::table( 'customers' ) . ' WHERE id=%d', $id ) );
		$owner_names = self::owner_names( $results );
		$return_args = array( 'page'=>'adc-customer-workspace' );
		foreach ( array( 'search','queue_page' ) as $key ) { if ( isset( $_GET[$key] ) && is_scalar( $_GET[$key] ) ) { $return_args[$key] = sanitize_text_field( wp_unslash( (string) $_GET[$key] ) ); } }
		echo '<p class="adc-customer-workspace-context">' . esc_html( self::text( 'التواريخ التالية بتوقيت الموقع: ', 'Dates below use the site timezone: ' ) . wp_timezone_string() ) . '</p><p><a class="button" href="' . esc_url( add_query_arg( $return_args, admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'العودة إلى قائمة العملاء', 'Back to customer list' ) ) . '</a></p><h2>' . esc_html( $name ) . '</h2>';
		foreach ( $results as $key => $rows ) {
			echo '<h2 id="section-'.esc_attr($key).'">' . esc_html( $sections[$key][0] ) . '</h2><p>' . esc_html( sprintf(self::text('السجلات ضمن صلاحياتك: %d','Records within your permissions: %d'),$pagination[$key]['total']) ) . '</p><table class="widefat striped">';
			$labels = array( 'id'=>array( 'الرقم', 'ID' ), 'stage'=>array( 'المرحلة', 'Stage' ), 'status'=>array( 'الحالة', 'Status' ), 'quote_number'=>array( 'رقم العرض', 'Quote number' ), 'quotation_id'=>array( 'العرض', 'Quotation' ), 'owner_user_id'=>array( 'المسؤول', 'Responsible' ), 'next_action_at'=>array( 'المتابعة', 'Follow-up' ), 'created_at'=>array( 'الإنشاء', 'Created' ), 'valid_until'=>array( 'الصلاحية', 'Validity date' ), 'expires_at'=>array( 'الانتهاء', 'Expiry' ), 'final_amount'=>array( 'الإجمالي', 'Total' ), 'deposit_required_amount'=>array( 'العربون المطلوب', 'Required deposit' ), 'deposit_amount'=>array( 'العربون المثبت', 'Verified deposit' ), 'deposit_refund_status'=>array( 'الاسترداد', 'Refund' ), 'amount'=>array( 'المبلغ', 'Amount' ), 'reference'=>array( 'المرجع', 'Reference' ), 'delivered_at'=>array( 'التسليم', 'Delivered' ) );
			if ( $rows ) { echo '<thead><tr>'; foreach ( array_keys( $rows[0] ) as $field ) { $label = $labels[$field] ?? array( $field, $field ); echo '<th>' . esc_html( self::text( $label[0], $label[1] ) ) . '</th>'; } echo '</tr></thead>'; } echo '<tbody>';
			foreach ( $rows as $row ) {
				echo '<tr>';
				foreach ( $row as $field => $value ) {
					if ( 'id' === $field && 'quotations' === $key ) { echo '<td><a href="' . esc_url( add_query_arg( array( 'page'=>'adc-sales-journey', 'quote_id'=>$value ), admin_url( 'admin.php' ) ) ) . '">#' . absint( $value ) . '</a></td>'; }
					elseif ( 'id' === $field && 'leads' === $key ) { echo '<td><a href="' . esc_url( add_query_arg( array( 'page'=>'adc-crm', 'lead_id'=>$value ), admin_url( 'admin.php' ) ) ) . '">#' . absint( $value ) . '</a></td>'; }
					elseif ('quotation_id' === $field) { echo '<td><a href="'.esc_url(add_query_arg(array('page'=>'adc-sales-journey','quote_id'=>$value),admin_url('admin.php'))).'">#'.absint($value).'</a></td>'; }
					elseif ('id' === $field && 'reservations' === $key) { echo '<td><a href="'.esc_url(add_query_arg(array('page'=>'adc-sales-journey','section'=>'reservations','reservation_id'=>$value),admin_url('admin.php'))).'">#'.absint($value).'</a></td>'; }
					elseif('id'===$field&&'sales'===$key){$target=current_user_can('adc_view_finance')||current_user_can('adc_approve_sales')||current_user_can('manage_options')?array('page'=>'adc-onyx-documents','sale_id'=>$value):array('page'=>'adc-sales-journey','quote_id'=>$row['quotation_id']);echo '<td><a href="'.esc_url(add_query_arg($target,admin_url('admin.php'))).'">#'.absint($value).'</a></td>';}
					elseif('id'===$field&&'deliveries'===$key&&(current_user_can('adc_approve_delivery')||current_user_can('adc_confirm_vehicle_vin'))){echo '<td><a href="'.esc_url(add_query_arg(array('page'=>'adc-delivery','delivery_id'=>$value),admin_url('admin.php'))).'">#'.absint($value).'</a></td>';}
					elseif('id'===$field&&'payments'===$key){echo '<td><a href="'.esc_url(add_query_arg(array('page'=>'adc-payments','payment_id'=>$value),admin_url('admin.php'))).'">#'.absint($value).'</a></td>';}
					else { echo '<td>' . esc_html( self::value( $field, $value, $owner_names ) ) . '</td>'; }
				}
				echo '</tr>';
			}
			if ( ! $rows ) { echo '<tr><td>' . esc_html( self::text( 'لا توجد سجلات ضمن نطاقك.', 'No records within your scope.' ) ) . '</td></tr>'; }
			echo '</tbody></table>';
			if($pagination[$key]['pages']>1){echo '<nav>'.wp_kses_post(paginate_links(array('base'=>str_replace('99999999','%#%',add_query_arg($key.'_paged',99999999)).'#section-'.$key,'format'=>'','current'=>$pagination[$key]['page'],'total'=>$pagination[$key]['pages']))).'</nav>';}
		}
		echo '</div>';
	}
}

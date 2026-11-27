<?php
namespace AutoDealership\Pricing;

defined( 'ABSPATH' ) || exit;

/** Display calculation only: imported and operational net prices remain unchanged. */
final class PublicVehiclePrice {
	public static function rate(): int {
		return min( 10000, max( 0, (int) get_option( 'adc_vat_rate_bps', 0 ) ) );
	}

	/** Return the configured plate fee in the smallest currency unit. */
	public static function plate_fee( string $type ): int {
		return PlateFeeService::default_fee( $type );
	}

	/** Return the localized admin/public label using the current configured amount. */
	public static function plate_label( string $type, int $post_id = 0 ): string {
		$amount = $post_id > 0 ? (int) PlateFeeService::context( $post_id, $type )['amount'] : self::plate_fee( $type );
		$copy   = 'commercial_transport' === sanitize_key( $type )
			? \AutoDealership\Core\ProductSetup::t( 'نقل تجاري — %s', 'Commercial transport — %s' )
			: \AutoDealership\Core\ProductSetup::t( 'نقل خصوصي — %s', 'Private transport — %s' );
		return sprintf( $copy, Money::display( $amount ) );
	}

	public static function plates( int $post_id ): int {
		return (int) PlateFeeService::context( $post_id, (string) get_post_meta( $post_id, '_car_plate_type', true ) )['amount'];
	}

	public static function calculate( int $net, int $post_id ): array {
		$p=ProfitMargin::policy();$margin=0;$taxable=$net;
		if($net>0&&$p['stage']==='before_tax'){$margin=ProfitMargin::amount($net,$p);if($net>PHP_INT_MAX-$margin){throw new \OverflowException('Public price exceeds the amount limit.');}$taxable=$net+$margin;}
		$amounts = $net > 0 ? Money::calculate( $taxable, 0, self::rate() ) : array( 'tax_amount'=>0, 'final_amount'=>0 );
		if($net>0&&$p['stage']==='after_tax'){
			$margin=ProfitMargin::amount($amounts['final_amount'],$p);
			// After-tax margin is VAT-inclusive. Extract its net component before taxing.
			$denominator=10000+self::rate();
			$net_margin=intdiv($margin,$denominator)*10000+intdiv(($margin%$denominator)*10000+intdiv($denominator,2),$denominator);
			if($net>PHP_INT_MAX-$net_margin){throw new \OverflowException('Public price exceeds the amount limit.');}
			$taxable=$net+$net_margin;
			$amounts=Money::calculate($taxable,0,self::rate());
		}
		$fee=$net>0?Money::parse(get_option('adc_pricing_fee_amount',0)):0;
		if(null===$fee){throw new \InvalidArgumentException('Invalid pricing fee.');}
		if($taxable>PHP_INT_MAX-$fee){throw new \OverflowException('Public price exceeds the amount limit.');}
		$amounts=$net>0?Money::calculate($taxable+$fee,0,self::rate()):array('tax_amount'=>0,'final_amount'=>0);
		$plate_context = $net > 0 ? PlateFeeService::context( $post_id, (string) get_post_meta( $post_id, '_car_plate_type', true ) ) : array( 'amount' => 0, 'type' => '', 'profile_id' => 0, 'profile_version' => 0, 'profile_name' => '', 'source' => 'none' );
		$plates = (int) $plate_context['amount'];
		if ( $amounts['final_amount'] > PHP_INT_MAX - $plates ) { throw new \OverflowException( 'Public price exceeds the amount limit.' ); }
		return array( 'base_amount'=>$net, 'taxable_amount'=>$taxable+$fee, 'fee_amount'=>$fee, 'margin_amount'=>$margin, 'margin_stage'=>$p['stage'], 'tax_amount'=>$amounts['tax_amount'], 'tax_rate_bps'=>self::rate(), 'plate_amount'=>$plates, 'plate_type'=>(string) $plate_context['type'], 'plate_profile_id'=>(int) $plate_context['profile_id'], 'plate_profile_version'=>(int) $plate_context['profile_version'], 'plate_profile_name'=>(string) $plate_context['profile_name'], 'final_amount'=>$amounts['final_amount'] + $plates );
	}

	public static function label( int $post_id ): string {
		$parts = array();
		// Resolve editable copy without the gettext currency-unit filter. The %s
		// tokens here are runtime values (VAT/amount), not unit placeholders.
		if ( self::rate() > 0 ) { $parts[] = sprintf( \AutoDealership\Core\ProductSetup::t( 'شامل ضريبة القيمة المضافة (%s%%)', 'Includes VAT (%s%%)' ), rtrim( rtrim( Money::decimal( self::rate() ), '0' ), '.' ) ); }
		if ( self::plates( $post_id ) > 0 ) { $parts[] = sprintf( \AutoDealership\Core\ProductSetup::t( 'شامل رسوم اللوحات: %s', 'Includes plate fees: %s' ), Money::display( self::plates( $post_id ) ) ); }
		$fee=Money::parse(get_option('adc_pricing_fee_amount',0));
		if($fee>0){$parts[]=(\AutoDealership\Core\Localization::language()==='en'?'Includes fees: ':'يشمل الرسوم: ').Money::display($fee);}
		return implode( ' · ', $parts );
	}

	/** Preserve the existing public contract without exposing internal margin policy fields. */
	public static function public_breakdown(array $amounts):array {
		return array_intersect_key($amounts,array_flip(array('base_amount','tax_amount','tax_rate_bps','plate_amount','final_amount')));
	}

	/** Same integer half-up arithmetic in SQL for displayed-price search and sorting. */
	public static function sql( string $net, string $post_id ): string {
		global $wpdb;
		$plates = PlateFeeService::sql( $post_id );
		$p=ProfitMargin::policy();$margin=static fn($base)=>$p['type']==='fixed'?(string)$p['value']:($p['type']==='percentage'?'FLOOR((CAST(('.$base.') AS DECIMAL(30,0))*'.$p['value'].'+5000)/10000)':'0');
		$base=$p['stage']==='before_tax'?'('.$net.'+'.$margin($net).')':$net;
		$gross='('.$base.'+FLOOR((CAST(('.$base.') AS DECIMAL(30,0))*'.self::rate().'+5000)/10000))';
		if($p['stage']==='after_tax'){
			$denominator=10000+self::rate();
			$base='('.$net.'+FLOOR((CAST(('.$margin($gross).') AS DECIMAL(30,0))*10000+'.intdiv($denominator,2).')/'.$denominator.'))';
			$gross='('.$base.'+FLOOR((CAST(('.$base.') AS DECIMAL(30,0))*'.self::rate().'+5000)/10000))';
		}
		$fee=Money::parse(get_option('adc_pricing_fee_amount',0));
		if(null===$fee){throw new \InvalidArgumentException('Invalid pricing fee.');}
		$base='('.$base.'+'.$fee.')';
		$gross='('.$base.'+FLOOR((CAST(('.$base.') AS DECIMAL(30,0))*'.self::rate().'+5000)/10000))';
		return '(CASE WHEN '.$net.'>0 THEN '.$gross.'+'.$plates.' ELSE 0 END)';
	}
}

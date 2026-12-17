<?php
/**
 * REST Onboarding Controller
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Controllers/Rest
 */

namespace SeQura\WC\Controllers\Rest;

use SeQura\Core\BusinessLogic\AdminAPI\AdminAPI;
use SeQura\Core\BusinessLogic\AdminAPI\Connection\Requests\ConnectionRequest;
use SeQura\Core\BusinessLogic\AdminAPI\Connection\Requests\OnboardingRequest;
use SeQura\Core\BusinessLogic\AdminAPI\Connection\Requests\ReRegisterWebhookRequest;
use SeQura\Core\BusinessLogic\AdminAPI\Connection\Responses\SuccessfulConnectionResponse;
use SeQura\Core\BusinessLogic\AdminAPI\Disconnect\Requests\DisconnectRequest;
use SeQura\Core\BusinessLogic\AdminAPI\GeneralSettings\Requests\StatisticalDataRequest;
use SeQura\Core\BusinessLogic\AdminAPI\Response\Response;
use SeQura\WC\Services\Log\Interface_Logger_Service;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * REST Onboarding Controller
 */
class Onboarding_REST_Controller extends REST_Controller {
	
	private const PARAM_ENVIRONMENT           = 'environment';
	private const PARAM_USERNAME              = 'username';
	private const PARAM_PASSWORD              = 'password';
	private const PARAM_DEPLOYMENT_ID         = 'deploymentId';
	private const PARAM_DEPLOYMENT            = 'deployment';
	private const PARAM_CONNECTION_DATA       = 'connectionData';
	private const PARAM_SEND_STATISTICAL_DATA = 'sendStatisticalData';
	private const PARAM_IS_FULL_DISCONNECT    = 'isFullDisconnect';

	/**
	 * Constructor.
	 *
	 * @param string $rest_namespace The namespace.
	 * @param Interface_Logger_Service $logger The logger service.
	 */
	public function __construct( 
		$rest_namespace, 
		Interface_Logger_Service $logger
	) {
		parent::__construct( $logger );
		$this->namespace = $rest_namespace;
		$this->rest_base = '/onboarding';
	}

	/**
	 * Register the API endpoints.
	 * 
	 * @return void
	 */
	public function register_routes() {
		$this->logger->log_debug( 'Hook executed', __FUNCTION__, __CLASS__ );
		$store_id_args = array( self::PARAM_STORE_ID => $this->get_arg_string() );

		$disconnect_args = array_merge(
			$store_id_args,
			array(
				self::PARAM_IS_FULL_DISCONNECT => $this->get_arg_bool(),
				self::PARAM_DEPLOYMENT_ID      => $this->get_arg_string(),
			)
		);

		$re_register_args = array_merge(
			$store_id_args,
			array(
				self::PARAM_ENVIRONMENT => array_merge(
					$this->get_arg_string(),
					array( 'enum' => array( 'sandbox', 'live' ) )
				),
				self::PARAM_MERCHANT_ID => $this->get_arg_string( false, '', array( $this, 'validate_is_string' ) ),
				self::PARAM_USERNAME    => $this->get_arg_string(),
				self::PARAM_PASSWORD    => $this->get_arg_string( true, null, null, array( $this, 'sanitize_raw_string' ) ),
				self::PARAM_DEPLOYMENT  => $this->get_arg_string(),
			)
		);

		$store_id = $this->url_param_pattern( self::PARAM_STORE_ID );

		$this->register_get( "data/{$store_id}", 'get_connection_data', $store_id_args );
		$this->register_post( "data/disconnect/{$store_id}", 'disconnect', $disconnect_args );
		$this->register_post( "data/connect/{$store_id}", 'connect', $store_id_args );
		$this->register_post( "data/re-register-webhooks/{$store_id}", 're_register_webhooks', $re_register_args );

		$this->register_get( "deployments/{$store_id}", 'get_deployments', $store_id_args );
	}

	/**
	 * Get connection data.
	 * 
	 * @param WP_REST_Request $request The request.
	 * 
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_connection_data( WP_REST_Request $request ) {
		/**
		 * Response
		 *
		 * @var Response $response */
		$response = AdminAPI::get()
		->connection( strval( $request->get_param( self::PARAM_STORE_ID ) ) )
		->getOnboardingData();
		return $this->build_response( $response );
	}

	/**
	 * Get deployments.
	 * 
	 * @param WP_REST_Request $request The request.
	 * 
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_deployments( WP_REST_Request $request ) {
		/**
		 * Response
		 *
		 * @var Response $response */
		$response = AdminAPI::get()
		->deployments( strval( $request->get_param( self::PARAM_STORE_ID ) ) )
		->getAllDeployments();
		return $this->build_response( $response );
	}

	/**
	 * Disconnects integration from the shop.
	 *
	 * @param WP_REST_Request $request The request.
	 * 
	 * @return WP_REST_Response|WP_Error
	 */
	public function disconnect( WP_REST_Request $request ) {
		/**
		 * Response
		 *
		 * @var Response $response */
		$response = AdminAPI::get()
		->disconnect( strval( $request->get_param( self::PARAM_STORE_ID ) ) )
		->disconnect(
			new DisconnectRequest(
				strval( $request->get_param( self::PARAM_DEPLOYMENT_ID ) ),
				(bool) $request->get_param( self::PARAM_IS_FULL_DISCONNECT )
			)
		);
		return $this->build_response( $response );
	}

	/**
	 * Disconnects integration from the shop.
	 *
	 * @param WP_REST_Request $request The request.
	 * 
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect( WP_REST_Request $request ) {
		/**
		 * Connection Data
		 * 
		 * @var array<array{merchantId?: string,
		 *     username?: string,
		 *     password?: string,
		 *     deployment?: string}> $connection_data_array */
		$connection_data_array = $request->get_param( self::PARAM_CONNECTION_DATA ) ?? array();
		$connection_requests   = array();
		foreach ( $connection_data_array as $conn_data ) {
			$connection_requests[] = new ConnectionRequest(
				strval( $request->get_param( self::PARAM_ENVIRONMENT ) ),
				strval( $conn_data[ self::PARAM_MERCHANT_ID ] ?? '' ),
				strval( $conn_data[ self::PARAM_USERNAME ] ?? '' ),
				strval( $conn_data[ self::PARAM_PASSWORD ] ?? '' ),
				strval( $conn_data[ self::PARAM_DEPLOYMENT ] ?? '' )
			);
		}

		$store_id = strval( $request->get_param( self::PARAM_STORE_ID ) );
		/**
		 * Response
		 *
		 * @var Response $response */
		$response = AdminAPI::get()
		->connection( $store_id )
		->connect(
			new OnboardingRequest( $connection_requests )
		);

		$send_statistical_data = $request->get_param( self::PARAM_SEND_STATISTICAL_DATA );
		if ( $response instanceof SuccessfulConnectionResponse && null !== $send_statistical_data ) {
			$this->save_statistical_data( $store_id, (bool) $send_statistical_data );
		}
		return $this->build_response( $response );
	}

	/**
	 * Register the store's webhooks again for one connected account.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function re_register_webhooks( WP_REST_Request $request ) {
		/**
		 * Response
		 *
		 * @var Response $response */
		$response = AdminAPI::get()
		->connection( strval( $request->get_param( self::PARAM_STORE_ID ) ) )
		->reRegisterWebhooks(
			new ReRegisterWebhookRequest(
				strval( $request->get_param( self::PARAM_ENVIRONMENT ) ),
				strval( $request->get_param( self::PARAM_MERCHANT_ID ) ),
				strval( $request->get_param( self::PARAM_USERNAME ) ),
				strval( $request->get_param( self::PARAM_PASSWORD ) ),
				strval( $request->get_param( self::PARAM_DEPLOYMENT ) )
			)
		);
		return $this->build_response( $response );
	}

	/**
	 * Save the statistical data choice, logging the failure instead of failing the request.
	 *
	 * @param string $store_id The store ID.
	 * @param bool   $send_statistical_data Whether seQura may collect statistical data.
	 */
	private function save_statistical_data( string $store_id, bool $send_statistical_data ): void {
		try {
			/**
			 * Response
			 *
			 * @var Response $response */
			$response = AdminAPI::get()
			->generalSettings( $store_id )
			->saveStatisticalData( new StatisticalDataRequest( $send_statistical_data ) );
			if ( ! $response->isSuccessful() ) {
				$this->logger->log_error( 'Failed to save the statistical data choice', __FUNCTION__, __CLASS__ );
			}
		} catch ( Throwable $e ) {
			$this->logger->log_throwable( $e, __FUNCTION__, __CLASS__ );
		}
	}

	/**
	 * Validate if the parameter is a string.
	 *
	 * @param mixed           $param The parameter.
	 * @param WP_REST_Request $request The request.
	 * @param string          $key The key.
	 */
	public function validate_is_string( $param, $request, $key ): bool {
		return is_string( $param );
	}

	/**
	 * Keep the string as sent, so stored credentials are not altered.
	 *
	 * @param mixed $param The parameter.
	 */
	public function sanitize_raw_string( $param ): string {
		return strval( $param );
	}
}

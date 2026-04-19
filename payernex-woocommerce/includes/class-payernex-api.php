<?php
/**
 * PayerNex HTTP client — create_order + get_order.
 *
 * @package PayerNex
 */

if (!defined('ABSPATH')) {
    exit;
}

class Payernex_API {

    /** @var string */
    private $api_key;

    /** @var Payernex_Logger */
    private $logger;

    public function __construct($api_key, Payernex_Logger $logger) {
        $this->api_key = (string) $api_key;
        $this->logger  = $logger;
    }

    /**
     * POST /api/v1/create-order.
     *
     * @param array $body
     * @return array The `data` object from the response.
     * @throws Exception
     */
    public function create_order(array $body) {
        $response = wp_remote_post(PAYERNEX_API_URL . '/api/v1/create-order', [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body'    => wp_json_encode($body),
        ]);

        return $this->parse($response, 'create_order');
    }

    /**
     * GET /api/v1/order/{ref}. Used for webhook double-verify.
     *
     * @param string $ref
     * @return array The `data` object from the response.
     * @throws Exception
     */
    public function get_order($ref) {
        $response = wp_remote_get(PAYERNEX_API_URL . '/api/v1/order/' . rawurlencode((string) $ref), [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Accept'        => 'application/json',
            ],
        ]);

        return $this->parse($response, 'get_order');
    }

    /**
     * @throws Exception
     */
    private function parse($response, $operation) {
        if (is_wp_error($response)) {
            $msg = 'HTTP transport error: ' . $response->get_error_message();
            $this->logger->error($operation . ' — ' . $msg);
            throw new Exception($msg);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw  = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);

        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $err = is_array($data) && isset($data['error']) ? $data['error'] : ('HTTP ' . $code);
            $this->logger->error($operation . ' — ' . $err, ['body' => $raw]);
            throw new Exception('PayerNex API error: ' . $err);
        }

        if (isset($data['success']) && $data['success'] !== true) {
            $err = isset($data['error']) ? $data['error'] : 'unknown';
            $this->logger->error($operation . ' — success=false: ' . $err, ['body' => $raw]);
            throw new Exception('PayerNex API error: ' . $err);
        }

        return isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
    }
}

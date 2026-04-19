<?php
/**
 * PayerNex logger — thin wrapper around WC_Logger gated by the gateway's debug option.
 *
 * @package PayerNex
 */

if (!defined('ABSPATH')) {
    exit;
}

class Payernex_Logger {

    /** @var bool */
    private $enabled;

    /** @var WC_Logger|null */
    private $logger = null;

    public function __construct($enabled = false) {
        $this->enabled = (bool) $enabled;
    }

    public function info($message, array $context = []) {
        $this->write('info', $message, $context);
    }

    public function warning($message, array $context = []) {
        $this->write('warning', $message, $context);
    }

    public function error($message, array $context = []) {
        $this->write('error', $message, $context);
    }

    private function write($level, $message, array $context) {
        if (!$this->enabled || !function_exists('wc_get_logger')) {
            return;
        }
        if ($this->logger === null) {
            $this->logger = wc_get_logger();
        }
        $line = is_string($message) ? $message : wp_json_encode($message);
        if (!empty($context)) {
            $line .= ' ' . wp_json_encode($context);
        }
        $this->logger->log($level, $line, ['source' => 'payernex']);
    }
}

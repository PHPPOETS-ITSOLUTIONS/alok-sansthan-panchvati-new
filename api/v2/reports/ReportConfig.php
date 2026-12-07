<?php

class ReportConfig
{
    private $settings;

    public function __construct()
    {
        $file = __DIR__ . '/config.local.php';
        $settings = is_readable($file) ? require $file : [];
        if (is_string($settings)) {
            $settings = ['ALOK_REPORTS_API_TOKEN' => $settings];
        }
        $this->settings = is_array($settings) ? $settings : [];
    }

    public function get($key, $default = '')
    {
        $value = getenv($key);
        if ($value !== false && ($value !== '' || $key === 'DB_PASS')) {
            return $value;
        }
        if (isset($this->settings[$key]) && is_string($this->settings[$key])) {
            return $this->settings[$key];
        }

        return $default;
    }
}

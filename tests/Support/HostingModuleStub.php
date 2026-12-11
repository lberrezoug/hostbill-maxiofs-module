<?php
declare(strict_types=1);

if (!class_exists('HostingModule')) {
    /** Stand-in for the HostBill class, limited to what the probe confirmed (2026-11-15). */
    abstract class HostingModule
    {
        public array $errors = [];
        public array $infos = [];
        /** @var list<string> messages passed to accountLog() */
        public array $accountLogs = [];
        protected $options = [];
        protected $details = [];
        public $account_details = [];
        public $account_config = null;
        public $client_data = [];
        public array $resources = [];

        public function addError($m) { $this->errors[] = $m; }
        public function addInfo($m) { $this->infos[] = $m; }
        public function resource($v) { return $this->resources[$v] ?? null; }
        public function setAccountConfig($c) { $this->account_config = $c; }
        public function accountLog($message) { $this->accountLogs[] = $message; }
    }
}

if (!class_exists('HostingWidget')) {
    /**
     * Stand-in for HostingWidget, limited to what the EasyDCIM and rebootsample widgets show:
     * properties $widgetfullname, $description, $config and clientFunction(&$module).
     */
    abstract class HostingWidget
    {
        protected $widgetfullname = '';
        protected $description = '';
        protected $config = [];

        abstract public function clientFunction(&$module);
    }
}

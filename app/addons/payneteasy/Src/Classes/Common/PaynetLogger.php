<?php

namespace Src\Classes\Common;

// Preventing direct access to the script, because it must be included by the "include" directive.
defined('BOOTSTRAP') or die('Access denied');

use \Src\Classes\Exception\PaynetException;

class PaynetLogger
{
    /**
     * First line of a log file: the web server runs the file as PHP and shows nothing.
     * The files directory is not closed for every web server (nginx ignores .htaccess).
     */
    const LOG_GUARD = "<?php die(); ?>\n";

    /**
     * Log level constants for messages.
     */
    const LOG_LEVEL_DEBUG = 'DEBUG';
    const LOG_LEVEL_ERROR = 'ERROR';

    /**
     * Field names that hold card data: their values are masked in every log line.
     * "pan" matches only as a separate word, so names such as "company" are not masked.
     */
    const CARD_FIELD_PATTERN = '/card|cvv|cvc|(?<![a-z])pan(?![a-z])/i';

    /**
     * Field names that hold a card security code: they are removed from every log line.
     */
    const CVV_FIELD_PATTERN = '/cvv|cvc/i';

    /**
     * Field names that hold customer personal data: their values are masked in every log line.
     */
    const PERSONAL_FIELD_PATTERN = '/e-?mail|phone|first[_-]?name|last[_-]?name|holder|address|zip|city|ip[_-]?address/i';

    /**
     * @var string The path to the log file.
     */
    private string $logFilePath;

    /**
     * @var array Options for customizing log messages.
     */
    private array $options = [
        'prepareAsJson' => true,
        'showCurrentDate' => true,
        'showLogLevel' => true,
        'additionalCommonText' => ''
    ];

    /**
     * @var array Custom log recording functions for different log levels.
     */
    private array $customRecordings = [];

    /**
     * @var PaynetLogger|null Singleton instance.
     */
    private static ?self $instance = null;


    /**
     * Private constructor to prevent direct instantiation.
     */
    private function __construct() {}


    /**
     * Get the singleton instance of the logger.
     *
     * @return self The logger instance.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }


    /**
     * Set the log file path.
     *
     * @param string $filePath The path to the log file.
     *
     * @return self
     */
    public function setLogFilePath(string $filePath = ''): self
    {
        if (empty($filePath)) {
            $filePath = dirname(__DIR__, 3) . '/log/paynet.log';
        }
        $this->logFilePath = $filePath;
        $this->createLogDirectory();

        return $this;
    }


    /**
     * Set an option for customizing log messages.
     *
     * @param string $option The option to set ('prepareAsJson', 'showLogLevel', or 'showCurrentDate').
     * @param mixed $value The value to set for the option.
     *
     * @return self
     */
    public function setOption(string $option, $value): self
    {
        if (array_key_exists($option, $this->options)) {
            $this->options[$option] = $value;
        }

        return $this;
    }


    /**
     * Set a custom log recording function for a specific log level.
     *
     * @param callable $fnc The custom log recording function.
     * @param string $logLevel The log level for which the function is set.
     *
     * @return self
     */
    public function setCustomRecording(callable $fnc, string $logLevel): self
    {
        $this->customRecordings[$logLevel] = $fnc;

        return $this;
    }


    /**
     * Log a message with the specified log level.
     *
     * @param string $message The log message.
     * @param string $logLevel The log level ('DEBUG' or 'ERROR').
     *
     * @return void
     */
    private function log(string $message, string $logLevel): void
    {
        try {
            if (isset($this->customRecordings[$logLevel]) && is_callable($this->customRecordings[$logLevel])) {
                $customFunc = $this->customRecordings[$logLevel];
                $customFunc($message);
            } else {
                $this->writeToFile($message);
            }
        } catch (\Exception | PaynetException $e) {
            // Handle a file write error
            error_log($e->getMessage());
        }
    }


    /**
     * Plain write to the file.
     *
     * @param string $message The log message.
     *
     * @return void
     */
    public function writeToFile(string $message)
    {
        $this->createLogDirectory();
        self::protectOldLogs(dirname($this->logFilePath));

        // The size check and the write are done under one lock: the guard line is
        // written once, as the first line of a new file
        $result = false;
        $handle = @fopen($this->logFilePath, 'c');
        if ($handle !== false) {
            if (flock($handle, LOCK_EX)) {
                $stat = fstat($handle);
                $text = (!$stat || $stat['size'] === 0 ? self::LOG_GUARD : '') . $message . PHP_EOL;
                fseek($handle, 0, SEEK_END);
                $result = fwrite($handle, $text) === strlen($text);
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
        if (!$result) {
            throw new PaynetException('Не удалось выполнить запись в файл логирования.');
        }
    }

    /**
     * Moves the open Payneteasy-*.log files written by older versions into protected
     * .log.php files, which the web server does not show.
     *
     * @param string $logDirectory
     *
     * @return void
     */
    public static function protectOldLogs(string $logDirectory): void
    {
        foreach ((array) glob(rtrim($logDirectory, '/') . '/Payneteasy-*.log') as $old) {
            $protected = $old . '.php';
            $text = @file_get_contents($old);
            if ($text !== false && @file_put_contents($protected, (is_file($protected) ? '' : self::LOG_GUARD) . $text, FILE_APPEND) !== false) {
                @unlink($old);
            }
        }
    }


    /**
     * Mask card data in the context before it is written.
     *
     * Values of card fields keep only the last four digits of a card number;
     * any other card field value is replaced by asterisks. CVV fields are removed.
     * Nested arrays and objects are processed too.
     *
     * @param mixed $data The context data.
     *
     * @return mixed The context data without card data.
     */
    private function maskCardData($data)
    {
        if (is_object($data)) {
            $data = get_object_vars($data);
        }
        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::CARD_FIELD_PATTERN, $key)) {
                if (preg_match(self::CVV_FIELD_PATTERN, $key)) {
                    unset($data[$key]);
                } else {
                    $data[$key] = $this->maskCardValue($value);
                }
                continue;
            }

            if (is_string($key) && preg_match(self::PERSONAL_FIELD_PATTERN, $key)) {
                $data[$key] = ($value === null || $value === '') ? $value : '***';
                continue;
            }

            $data[$key] = $this->maskCardData($value);
        }

        return $data;
    }


    /**
     * Mask a single card field value.
     *
     * @param mixed $value The field value.
     *
     * @return mixed The masked value.
     */
    private function maskCardValue($value)
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (is_array($value)) {
            return '***';
        }

        $digits = preg_replace('/\D/', '', (string) $value);

        // A card number has 13 to 19 digits: keep only the last four
        if (strlen($digits) >= 13 && strlen($digits) <= 19) {
            return str_repeat('X', strlen($digits) - 4) . substr($digits, -4);
        }

        return '***';
    }


    /**
     * Prepare a log message with optional context and log level.
     *
     * @param string $message The log message.
     * @param array $context Optional context data to log with the message.
     * @param string $logLevel The log level ('DEBUG' or 'ERROR').
     *
     * @return string The prepared log message.
     */
    private function prepareMessage(string $message, array $context, string $logLevel): string
    {
        // Card data never reaches the log file, whatever the level or the destination
        $context = (array) $this->maskCardData($context);

        $resultMessage = '';

        if ($this->options['showCurrentDate']) {
            $resultMessage .= '[' . date('Y-m-d H:i:s') . '] ';
        }

        if ($this->options['showLogLevel']) {
            $resultMessage .= $logLevel . ' ';
        }

        if (!empty($this->options['additionalCommonText'])) {
            $resultMessage .= (string) $this->options['additionalCommonText'] . ' ';
        }

        $resultMessage .= $message;

        if (!empty($context) && is_array($context)) {
            $resultMessage .= ' Context: ' . PHP_EOL;
            $resultMessage .= $this->options['prepareAsJson'] ? json_encode($context, JSON_UNESCAPED_UNICODE) : print_r($context, true);
        }

        return $resultMessage;
    }


    /**
     * Log a debug message with optional context.
     *
     * @param string $message The debug message.
     * @param array $context Optional context data to log with the message.
     *
     * @return void
     */
    public function debug(string $message, array $context = []): void
    {
        $message = $this->prepareMessage($message, $context, self::LOG_LEVEL_DEBUG);
        $this->log($message, self::LOG_LEVEL_DEBUG);
    }


    /**
     * Log an error message with optional context.
     *
     * @param string $message The error message.
     * @param array $context Optional context data to log with the message.
     *
     * @return void
     */
    public function error(string $message, array $context = []): void
    {
        $message = $this->prepareMessage($message, $context, self::LOG_LEVEL_ERROR);
        $this->log($message, self::LOG_LEVEL_ERROR);
    }


    /**
     * Create the log directory if it does not exist.
     *
     * @return void
     */
    private function createLogDirectory(): void
    {
        $logDirectory = dirname($this->logFilePath);
        if (!is_dir($logDirectory)) {
            mkdir($logDirectory, 0750, true);
        }
    }
}

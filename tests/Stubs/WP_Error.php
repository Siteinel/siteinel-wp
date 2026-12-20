<?php

/**
 * Minimal WP_Error stand-in for unit tests (same public surface the plugin uses).
 */
class WP_Error
{
    /** @var array<string, list<string>> */
    public array $errors = [];

    /** @var array<string, mixed> */
    public array $error_data = [];

    public function __construct(string $code = '', string $message = '', mixed $data = '')
    {
        if ($code !== '') {
            $this->errors[$code][] = $message;
            if ($data !== '') {
                $this->error_data[$code] = $data;
            }
        }
    }

    public function get_error_code(): string
    {
        return (string) (array_key_first($this->errors) ?? '');
    }

    public function get_error_message(string $code = ''): string
    {
        $code = $code !== '' ? $code : $this->get_error_code();

        return $this->errors[$code][0] ?? '';
    }

    public function get_error_data(string $code = ''): mixed
    {
        $code = $code !== '' ? $code : $this->get_error_code();

        return $this->error_data[$code] ?? null;
    }
}

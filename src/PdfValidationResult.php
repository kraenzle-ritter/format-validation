<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

final class PdfValidationResult
{
    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    public function __construct(
        public readonly bool $passed,
        public readonly string $tool,
        public readonly array $errors = [],
        public readonly array $warnings = [],
        public readonly ?int $pageCount = null,
        public readonly ?int $exitCode = null,
    ) {}

    /**
     * @param  array<int, string>  $warnings
     */
    public static function ok(string $tool, ?int $pageCount = null, array $warnings = []): self
    {
        return new self(
            passed: true,
            tool: $tool,
            warnings: $warnings,
            pageCount: $pageCount,
            exitCode: 0,
        );
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    public static function failed(string $tool, array $errors, array $warnings = [], ?int $exitCode = null): self
    {
        return new self(
            passed: false,
            tool: $tool,
            errors: $errors,
            warnings: $warnings,
            exitCode: $exitCode,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'passed' => $this->passed,
            'tool' => $this->tool,
            'errors' => $this->errors,
            'warnings' => $this->warnings,
            'pageCount' => $this->pageCount,
            'exitCode' => $this->exitCode,
        ];
    }
}

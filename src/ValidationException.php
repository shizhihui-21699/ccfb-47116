<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 业务异常：请求数据不合法或车辆轴数/类型不在简化标准分档范围内。
 * code 为机器可读错误码，errors 为逐字段的人类可读问题清单。
 */
class ValidationException extends \RuntimeException
{
    /** @var string */
    protected $errorCode;

    /** @var string[] */
    protected $errors;

    /**
     * @param string   $errorCode 错误码，如 VALIDATION_ERROR / UNSUPPORTED_VEHICLE_CLASS
     * @param string   $message   主错误信息
     * @param string[] $errors     明细错误
     */
    public function __construct(string $errorCode, string $message, array $errors = [])
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->errors = array_values($errors);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return string[]
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}

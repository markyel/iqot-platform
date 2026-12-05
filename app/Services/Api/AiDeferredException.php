<?php

namespace App\Services\Api;

/**
 * Несрочная задача ИИ (мониторинг) не получила место на своём шлюзе и в платный резерв не пошла — повторить позже.
 * Не сбой страницы/товара: счётчики неудач не растут.
 */
class AiDeferredException extends \RuntimeException
{
}

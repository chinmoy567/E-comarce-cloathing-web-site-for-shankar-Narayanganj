<?php

namespace App\Enums;

/** customer_risk_checks.risk_level (09-fraud-risk-check §7.6). */
enum RiskLevel: string
{
    case LOW = 'LOW';
    case MEDIUM = 'MEDIUM';
    case HIGH = 'HIGH';
    case UNKNOWN = 'UNKNOWN';
    case CHECK_FAILED = 'CHECK_FAILED';
}

<?php

namespace App\Enums;

/** report_exports.report: the reports that can be exported as CSV (spec 20). */
enum ReportName: string
{
    case SALES_SUMMARY = 'sales-summary';
    case SALES_TREND = 'sales-trend';
    case SALES_BY_PRODUCT = 'sales-by-product';
    case SALES_BY_CATEGORY = 'sales-by-category';
    case ORDERS_SUMMARY = 'orders-summary';
    case PAYMENTS_SUMMARY = 'payments-summary';
    case PRODUCTS_PERFORMANCE = 'products-performance';
    case PRODUCTS_STOCK = 'products-stock';
    case CUSTOMERS_SUMMARY = 'customers-summary';
    case SHIPMENTS_SUMMARY = 'shipments-summary';
    case COUPONS_SUMMARY = 'coupons-summary';
}

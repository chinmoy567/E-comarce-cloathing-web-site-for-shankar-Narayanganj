<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Customers\CustomerListRequest;
use App\Http\Requests\Admin\Customers\CustomerOrdersRequest;
use App\Http\Requests\Admin\Customers\UpdateCustomerRequest;
use App\Services\Customers\CustomerAdminService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Customer management (spec 13, 05-admin-operations 5.7): one record type, told apart by account type. Payment-related
 * detail needs payment.view on top of customer.view; without it that section is not built at all.
 */
final class CustomerController extends Controller
{
    public function __construct(private readonly CustomerAdminService $customers) {}

    public function index(CustomerListRequest $request): View
    {
        $filters = $request->filterValues();

        return view('admin.customers.index', [
            'customers' => $this->customers->paginate($filters, $request->pageSize(), $request->page())->withQueryString(),
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, string $customer): View|JsonResponse
    {
        $model = $this->customers->find($customer);
        $detail = $this->customers->detail($model, $request->user('admin')->can('payment.view'));

        if ($request->expectsJson()) {
            $payload = [
                'id' => $model->id,
                'fullName' => $model->full_name,
                'phoneNumber' => $model->phone_number,
                'email' => $model->email,
                'accountType' => $model->account_type->value,
                'accountActive' => $detail['accountActive'],
                'stats' => $detail['stats'],
            ];
            if (array_key_exists('payment', $detail)) {
                $payload['payment'] = $detail['payment'];
            }

            return ApiResponse::ok($payload);
        }

        return view('admin.customers.show', $detail);
    }

    public function orders(CustomerOrdersRequest $request, string $customer): View
    {
        $model = $this->customers->find($customer);

        return view('admin.customers.orders', [
            'customer' => $model,
            'orders' => $this->customers->orders($model->id, $request->pageSize(), $request->page())->withQueryString(),
        ]);
    }

    public function update(UpdateCustomerRequest $request, string $customer): RedirectResponse|JsonResponse
    {
        try {
            $updated = $this->customers->update($customer, $request->user('admin'), $request->changes());
        } catch (AppException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }

            return back()->withInput()->withErrors(['catalogue' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return ApiResponse::ok(['id' => $updated->id, 'fullName' => $updated->full_name]);
        }

        return back()->with('status', 'Customer details saved.');
    }
}

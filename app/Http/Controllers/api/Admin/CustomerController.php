<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\User;
use App\Models\Order;
use App\Models\Customer;
use Illuminate\Http\Request;
use App\Exports\CustomerExport;
use App\Imports\CustomerImport;
use App\Models\CustomerAddress;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Resources\OrderResource;
use App\Http\Resources\MyOrderResource;
use App\Http\Resources\CustomerResource;
use App\Models\Store;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{

    public function index(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            // Everything the response reads is loaded here, once per page:
            //  - orders: placed orders only (the response lists only those;
            //    drafts were loaded and then filtered out);
            //  - product content / seo / identifiers and the shipment, which
            //    OrderResource reads for every item / order (one query each
            //    before). brand and categories stay unloaded: OrderResource
            //    returns them only when loaded, so loading them would change
            //    the response;
            //  - the order's customer with its placed-order count
            //    (CustomerResource totalOrders), instead of a count per order.
            $query = Customer::with([
                'addresses',
                'billingInformations',
                'orders' => fn ($orders) => $orders->where('is_draft', 0),
                'orders.items.product' => fn ($product) => $product->with(['images', 'content', 'seo', 'identifiers']),
                'orders.customer' => fn ($customer) => $customer->withCount(['orders as total_orders' => fn ($o) => $o->where('is_draft', 0)]),
                'orders.billingInformation',
                'orders.notes',
                'orders.payment',
                'orders.shipment',
            ])->where('store_id', $storeId)

            // Always exclude guest records, regardless of search filters
            ->where(function ($q) {
                $q->where('user_type', '!=', 'guest')
                ->orWhereNull('user_type');
            });

            $search = $request->input('searchKeywords', $request->input('search'));

            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where(DB::raw("CONCAT(first_name,' ',last_name)"), 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('customer_group', 'like', "%{$search}%")
                        ->orWhere('company_name', 'like', "%{$search}%");
                });

            }

            if ($request->filled('startsWith')) {
                $query->where('first_name', 'like', $request->input('startsWith') . '%');
            }

            if ($request->filled('phone')) {
                $query->where('phone', 'like', '%' . $request->input('phone') . '%');
            }

            if ($request->filled('country')) {
                $query->where('country', $request->input('country'));
            }

            if ($request->filled('stateProvince')) {
                $query->where('state', $request->input('stateProvince'));
            }

            if ($request->filled('customerIdFrom')) {
                $query->where('id', '>=', $request->input('customerIdFrom'));
            }

            if ($request->filled('customerIdTo')) {
                $query->where('id', '<=', $request->input('customerIdTo'));
            }

            if ($request->filled('creditFrom')) {
                $query->where('store_credit', '>=', $request->input('creditFrom'));
            }

            if ($request->filled('creditTo')) {
                $query->where('store_credit', '<=', $request->input('creditTo'));
            }

            if ($request->filled('customerGroup')) {
                $query->where('customer_group', $request->input('customerGroup'));
            }

            // Customer Groups > "View customers": the customers of one group.
            if ($request->filled('customerGroupId')) {
                $group = \App\Services\Customers\CustomerGroups::installed()
                    ? \App\Models\CustomerGroup::query()->where('store_id', $storeId)->find((int) $request->input('customerGroupId'))
                    : null;
                $group
                    ? $query->whereRaw('LOWER(TRIM(customer_group)) = ?', [mb_strtolower(trim($group->name))])
                    : $query->whereRaw('1 = 0');
            }

            // dateJoined (BigCommerce "Date joined") and orderCountFrom /
            // orderCountTo (BigCommerce "Number of orders").
            if ($problem = $this->applyJoinedAndOrderCountFilters($query, $request)) {
                return $problem;
            }

            if ($request->filled('ordersFrom') || $request->filled('ordersTo')) {
                $query->whereHas('orders', function ($q) use ($request) {
                    $q->where('is_draft', 0);

                    // An order-number range (numeric), not orders.id.
                    if ($request->filled('ordersFrom')) {
                        $q->whereRaw('CAST(order_number AS DECIMAL(30,0)) >= ?', [(string) $request->input('ordersFrom')]);
                    }

                    if ($request->filled('ordersTo')) {
                        $q->whereRaw('CAST(order_number AS DECIMAL(30,0)) <= ?', [(string) $request->input('ordersTo')]);
                    }
                });
            }

            $query->withCount([
                'orders as orders_count' => function ($q) {
                    $q->where('is_draft', 0);
                },
            ]);

            $sortBy    = strtolower((string) $request->input('sortBy', 'id'));
            $sortOrder = strtolower((string) $request->input(
                'sortOrder',
                $request->input('sortDirection', 'desc')
            ));
            $sortOrder = $sortOrder === 'asc' ? 'asc' : 'desc';

            $sortMap = [
                'id'         => 'id',
                'name'       => 'name',
                'email'      => 'email',
                'phone'      => 'phone',
                'orders'     => 'orders_count',
                // sortBy is lower-cased above: "joinDate" arrives as "joindate".
                'joindate'   => 'created_at',
                'join_date'  => 'created_at',
                'datejoined' => 'created_at',
                'date'       => 'created_at',
                'created_at' => 'created_at',
                'createdat'  => 'created_at',
            ];

            $sortColumn = $sortMap[$sortBy] ?? 'id';

            if ($sortColumn === 'name') {
                $query->orderBy('first_name', $sortOrder)
                    ->orderBy('last_name', $sortOrder)
                    ->orderBy('id', $sortOrder);
            } elseif ($sortColumn === 'orders_count') {
                $query->orderBy('orders_count', $sortOrder)
                    ->orderBy('id', 'desc');
            } else {
                $query->orderBy($sortColumn, $sortOrder)
                    ->orderBy('id', 'desc');
            }

            $customers = $query->paginate($request->input('pageSize', 50));

            // Coupon types (OrderResource couponType / shippingCostAfterDiscount)
            // of every listed order in one batch instead of one lookup per order.
            \App\Support\OrderCouponShipping::preloadCouponTypes(
                $customers->getCollection()->flatMap(fn ($customer) => $customer->orders),
                (int) $storeId
            );

            $customers->getCollection()->transform(function ($customer) {
                $orders = $customer->orders
                    ->where('is_draft', 0)
                    ->sortByDesc('id')
                    ->values();

                $currentOrders = $orders->filter(function ($order) {
                    return !in_array($order->status, [
                        'Completed',
                        'Cancelled',
                        'Refunded',
                        'Declined',
                    ]);
                })->values();

                $pastOrders = $orders->filter(function ($order) {
                    return in_array($order->status, [
                        'Completed',
                        'Cancelled',
                        'Refunded',
                        'Declined',
                    ]);
                })->values();

                return [
                    'id'                  => $customer->id,
                    'firstName'           => $customer->first_name,
                    'lastName'            => $customer->last_name,
                    'email'               => $customer->email,
                    'phone'               => $customer->phone,
                    'companyName'         => $customer->company_name,
                    'address'             => $customer->address,
                    'addressLine2'        => $customer->address_line_2,
                    'city'                => $customer->city,
                    'state'               => $customer->state,
                    'zip'                 => $customer->zip,
                    'country'             => $customer->country,
                    'customerGroup'       => $customer->customer_group,
                    'customerGroupId'     => \App\Services\Customers\CustomerGroups::named((int) $customer->store_id, $customer->customer_group)?->id,
                    'storeCredit'         => $customer->store_credit,
                    'receiveReviewEmails' => $customer->receive_review_emails,
                    'joinDate'            => \App\Support\StoreFormat::date($customer->created_at, $customer->store_id),
                    'addresses'           => $customer->addresses,
                    'billingInformations' => $customer->billingInformations,
                    'totalOrders'         => $orders->count(),
                    'currentOrders'       => OrderResource::collection($currentOrders),
                    'pastOrders'          => OrderResource::collection($pastOrders),
                ];
            });

            return response()->json([
                'status'     => true,
                'message'    => 'Customer list fetched.',
                'data'       => $customers->items(),
                'pagination' => [
                    'total'    => $customers->total(),
                    'page'     => $customers->currentPage(),
                    'pageSize' => $customers->perPage(),
                    'lastPage' => $customers->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    public function show($id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $customer = Customer::with(['addresses', 'billingInformations'])
                ->where('store_id', $storeId)
                ->findOrFail($id);
            return response()->json([
                'status' => true,
                'message' => 'Customer retrieved.',
                'data' => new CustomerResource($customer)
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Customer not found.'], 404);
        }
    }

    public function showByEmail(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $request->validate([
                'email' => 'required|email',
            ]);

            $customer = Customer::where('store_id', $storeId)
                ->where('email', $request->query('email'))
                ->first();

            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer not found.'
                ], 404);
            }

            return response()->json([
                'status' => true,
                'email' => $customer->email
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // public function store(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         $validated = $request->validate([
    //             'firstName'            => 'nullable|string|max:255',
    //             'lastName'             => 'nullable|string|max:255',
    //             'email'                => [
    //                 'nullable',
    //                 'email',
    //                 Rule::unique('customers')->where(function ($query) use ($storeId) {
    //                     return $query->where('store_id', $storeId);
    //                 }),
    //             ],
    //             'phone'                 => 'nullable|string|max:20',
    //             'address'               => 'nullable|string',
    //             'companyName'           => 'nullable|string|max:255',
    //             'customerGroup'         => 'nullable|string|max:255',
    //             'storeCredit'           => 'nullable|numeric',
    //             'country'               => 'nullable|string|max:100',
    //             'state'                 => 'nullable|string|max:100',
    //             'taxExemptCode'         => 'nullable|string|max:50',
    //             'receiveReviewEmails'   => 'nullable|boolean',
    //             'forcePasswordReset'    => 'nullable|boolean',
    //             'password'              => 'nullable|string|min:7|confirmed',
    //         ]);

    //         $validated['store_id'] = $storeId;

    //         // ✅ Rename to match DB columns
    //         $validated['first_name'] = $validated['firstName'] ?? null;
    //         $validated['last_name'] = $validated['lastName'] ?? null;
    //         $validated['company_name'] = $validated['companyName'] ?? null;
    //         $validated['customer_group'] = $validated['customerGroup'] ?? null;
    //         $validated['store_credit'] = $validated['storeCredit'] ?? null;
    //         $validated['tax_exempt_code'] = $validated['taxExemptCode'] ?? null;

    //         // ✅ Remove camelCase keys
    //         unset(
    //             $validated['firstName'],
    //             $validated['lastName'],
    //             $validated['companyName'],
    //             $validated['customerGroup'],
    //             $validated['storeCredit'],
    //             $validated['taxExemptCode']
    //         );

    //         // ✅ Don't set name in $validated (no such column in customers)
    //         // $validated['name'] = ...  ← REMOVE this line

    //         // ✅ Handle password only for User
    //         if (!empty($validated['password'])) {
    //             $rawPassword = $validated['password']; // keep original for user table
    //             unset($validated['password']); // Don't save password to customer
    //         }

    //         $customer = Customer::create($validated);

    //         // 🔑 Create corresponding User (for authentication)
    //             if (!empty($validated['email']) && !empty($rawPassword ?? null)) {
    //             $fullName = trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? ''));

    //             User::create([
    //                 'name'        => $fullName,
    //                 'email'       => $customer->email,
    //                 'password'    => Hash::make($rawPassword),
    //                 'customer_id' => $customer->id,
    //                 'store_id'    => $storeId
    //             ]);
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Customer created.',
    //             'customer' => new CustomerResource($customer)
    //         ], 201);

    //     } catch (ValidationException $e) {
    //         return response()->json(['errors' => $e->errors()], 422);
    //     } catch (\Exception $e) {
    //         return response()->json(['error' => $e->getMessage()], 500);
    //     }
    // }



    public function store(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store ID is required.',
                ], 400);
            }

            $validated = $request->validate([
                'firstName'            => 'nullable|string|max:255',
                'lastName'             => 'nullable|string|max:255',
                'email'                => [
                    'nullable',
                    'email',
                    Rule::unique('customers')->where(fn($q) => $q->where('store_id', $storeId)),
                ],
                'phone'                 => 'nullable|string|max:20',
                'companyName'           => 'nullable|string|max:255',
                'customerGroup'         => 'nullable|string|max:255',
                // Customer Groups dropdown: the group's id (wins over customerGroup).
                'customerGroupId'       => 'nullable|integer',
                'storeCredit'           => 'nullable|numeric',
                'country'               => 'nullable|string|max:100',
                'state'                 => 'nullable|string|max:100',
                'city'                  => 'nullable|string|max:100',
                'address'               => 'nullable|string|max:255',
                'taxExemptCode'         => 'nullable|string|max:50',
                'receiveReviewEmails'   => 'nullable|boolean',
                'forcePasswordReset'    => 'nullable|boolean',
                // Optional, as in BigCommerce (the customer can set their own
                // with the reset link / "Forgot password"). When given: the
                // same rule as every customer password, at least 8 characters.
                'password'              => 'nullable|string|min:8|confirmed',
                // Staff notes on the customer (BigCommerce Customer details
                // > Notes), as update-customer already accepts.
                'notes'                 => 'nullable|string',
                'addresses'             => 'nullable|array',
                'addresses.*.addressLine1' => 'required|string|max:255',
                'addresses.*.addressLine2' => 'nullable|string|max:255',
                'addresses.*.city'         => 'nullable|string|max:100',
                'addresses.*.state'        => 'nullable|string|max:100',
                'addresses.*.zip'          => 'nullable|string|max:20',
                'addresses.*.country'      => 'nullable|string|max:100',
                'addresses.*.firstName'    => 'nullable|string|max:255',
                'addresses.*.lastName'     => 'nullable|string|max:255',
                'addresses.*.phone'        => 'nullable|string|max:20',
                'addresses.*.companyName'  => 'nullable|string|max:255',
                'addresses.*.type'         => 'nullable|string|max:50',
                'addresses.*.isDefault'    => 'nullable|boolean',
            ]);

            $validated['store_id'] = $storeId;

            // customerGroupId (dropdown) or customerGroup (name). Neither
            // sent: the "default group for new customers", as BigCommerce.
            if ($problem = $this->resolveCustomerGroup($validated, $request, $storeId, true)) {
                return $problem;
            }

            $map = [
                'firstName'           => 'first_name',
                'lastName'            => 'last_name',
                'companyName'         => 'company_name',
                'customerGroup'       => 'customer_group',
                'storeCredit'         => 'store_credit',
                'taxExemptCode'       => 'tax_exempt_code',
                'receiveReviewEmails' => 'receive_review_emails',
                'forcePasswordReset'  => 'force_password_reset',
            ];

            foreach ($map as $k => $v) {
                if (isset($validated[$k])) {
                    $validated[$v] = $validated[$k];
                    unset($validated[$k]);
                }
            }

            $rawPassword = $validated['password'] ?? null;
            unset($validated['password']);

            $addresses = $validated['addresses'] ?? [];
            unset($validated['addresses']);

            $flatAddress = $validated['address'] ?? null;
            unset($validated['address']);

            $city        = $validated['city'] ?? '';
            $state       = $validated['state'] ?? '';
            $country     = $validated['country'] ?? '';
            $phone       = $validated['phone'] ?? '';
            $companyName = $validated['company_name'] ?? '';

            $customer = Customer::create($validated);

            $firstName = $customer->first_name ?? '';
            $lastName  = $customer->last_name ?? '';

            if ($flatAddress) {
                $customer->addresses()->create([
                    'store_id'       => $storeId,
                    'first_name'     => $firstName,
                    'last_name'      => $lastName,
                    'company_name'   => $companyName,
                    'phone_number'   => $phone,
                    'address_line_1' => $flatAddress,
                    'address_line_2' => '',
                    'city'           => $city,
                    'state'          => $state,
                    'zip'            => '',
                    'country'        => $country,
                    'is_default'     => true,
                    'type'           => 'shipping',
                ]);

                $customer->update(['address' => $flatAddress]);
            }

            foreach ($addresses as $index => $addr) {
                $customer->addresses()->create([
                    'store_id'       => $storeId,
                    'first_name'     => $addr['firstName'] ?? $firstName,
                    'last_name'      => $addr['lastName'] ?? $lastName,
                    'company_name'   => $addr['companyName'] ?? $companyName,
                    'phone_number'   => $addr['phone'] ?? $phone,
                    'address_line_1' => $addr['addressLine1'] ?? '',
                    'address_line_2' => $addr['addressLine2'] ?? '',
                    'city'           => $addr['city'] ?? '',
                    'state'          => $addr['state'] ?? '',
                    'zip'            => $addr['zip'] ?? '',
                    'country'        => $addr['country'] ?? '',
                    'is_default'     => $addr['isDefault'] ?? ($index === 0 && !$flatAddress),
                    'type'           => $addr['type'] ?? 'shipping',
                ]);
            }

            // Welcome email follows the store's "account_created" template toggle.
            $sendWelcomeEmail = app(\App\Services\TransactionalEmailService::class)
                ->isEnabled($storeId, 'account_created');

            // Without a password (BigCommerce: the password is optional) the
            // login is still created, with a random password nobody knows, so
            // the customer can set their own through the welcome email's link
            // or "Forgot password". An existing login of this email is kept.
            $createLogin = !empty($customer->email) && (
                $rawPassword
                || !User::on('tenant')
                    ->whereRaw('LOWER(email) = ?', [strtolower((string) $customer->email)])
                    ->where('store_id', $storeId)
                    ->exists()
            );

            if ($createLogin) {
                // ECOMAPI-12: shopper logins live in the tenant database; on
                // api/dashboard/* the User model would otherwise use central.
                $storeUser = User::on('tenant')->create([
                    'name'        => trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')),
                    'email'       => $customer->email,
                    'password'    => Hash::make($rawPassword ?: \Illuminate\Support\Str::random(40)),
                    'customer_id' => $customer->id,
                    'store_id'    => $storeId,
                    'userRole'    => 2,
                ]);

                if ($sendWelcomeEmail) {
                    try {
                        $store = Store::on('central')
                            ->where('legacy_store_id', $storeId)
                            ->first();
                        $frontendUrl = rtrim($store?->base_url ?? '#', '/');

                        $resetToken = \Illuminate\Support\Facades\Password::broker()->createToken($storeUser);
                        $resetLink  = $frontendUrl . '/auth/reset-password?token=' . $resetToken
                            . '&email=' . urlencode($customer->email);

                        Mail::to($customer->email)->send(
                            new \App\Mail\WelcomeLoginMail(
                                $storeUser->name,
                                $customer->email,
                                $resetLink,
                                $storeId
                            )
                        );
                    } catch (\Exception $mailEx) {
                        \Log::error('NEW CUSTOMER WELCOME LOGIN EMAIL FAILED', [
                            'error' => $mailEx->getMessage(),
                            'email' => $customer->email,
                        ]);
                    }
                }
            }

            $customer = Customer::with('addresses')->find($customer->id);

            // ===================== STAFF LOG: CUSTOMER CREATED =====================
            \App\Services\StoreLogService::staffAction(
                'Customer ' . $this->customerLogLabel($customer) . ' created',
                'customer_create',
                'Customer',
                $customer->id,
                null,
                [
                    'first_name'     => $customer->first_name,
                    'last_name'      => $customer->last_name,
                    'email'          => $customer->email,
                    'customer_group' => $customer->customer_group,
                ],
                (int) $storeId
            );

            return response()->json([
                'status'  => true,
                'message' => 'Customer created successfully',
                'data'    => new CustomerResource($customer)
            ], 201);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function checkEmail(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store ID is required.',
                ], 400);
            }

            $request->validate([
                'email' => 'required|email',
            ]);

            $email = trim($request->input('email'));

            $exists = Customer::where('store_id', $storeId)
                ->where('email', $email)
                ->exists();

            // Agar email pehle se hai
            if ($exists) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The email has already been taken.',
                ]);
            }

            // Agar email nahi hai → sirf success (koi error message nahi)
            return response()->json([
                'status'  => true,
                'message' => 'Success',
            ]);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            // Storefront (/web/customers/update-customer/{id}): a shopper may
            // only update their own customer record, and never the fields a
            // merchant controls (store credit, group, forced reset, tax code).
            $isStorefront = $request->is('api/web/*');
            $shopper = null;
            if ($isStorefront) {
                $shopper = auth('sanctum')->user();
                // Own record only, and only a shopper of this store (no IDOR).
                if (
                    !$shopper
                    || empty($shopper->customer_id)
                    || (int) $shopper->customer_id !== (int) $id
                    || (int) $shopper->store_id !== (int) $storeId
                ) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You can only update your own account.',
                    ], 403);
                }
                foreach (['storeCredit', 'customerGroup', 'customerGroupId', 'forcePasswordReset', 'taxExemptCode', 'notes'] as $merchantField) {
                    $request->request->remove($merchantField);
                    if ($request->isJson()) {
                        $request->json()->remove($merchantField);
                    }
                }
            }

            $customer = Customer::with('addresses')->where('store_id', $storeId)->findOrFail($id);

            $validated = $request->validate([
                'firstName'            => 'sometimes|string|max:255',
                'lastName'             => 'sometimes|string|max:255',
                'email'                => [
                    'sometimes',
                    'email',
                    Rule::unique('customers')->ignore($id)->where(fn($q) => $q->where('store_id', $storeId)),
                ],
                'phone'                 => 'nullable|string|max:20',
                'companyName'           => 'nullable|string|max:255',
                'customerGroup'         => 'nullable|string|max:255',
                // Customer Groups dropdown: the group's id; null removes the group.
                'customerGroupId'       => 'nullable|integer',
                'storeCredit'           => 'nullable|numeric',
                'country'               => 'nullable|string|max:100',
                'state'                 => 'nullable|string|max:100',
                'address'               => 'nullable|string|max:255',
                'taxExemptCode'         => 'nullable|string|max:50',
                'receiveReviewEmails'   => 'nullable|boolean',
                'forcePasswordReset'    => 'nullable|boolean',
                // Same rule as every new customer password: at least 8 characters.
                'password'              => 'nullable|string|min:8|confirmed',
                // Storefront password change: the current password is required
                // (only verified, never length-checked, so older passwords work).
                'currentPassword'       => $isStorefront ? 'nullable|required_with:password|string' : 'nullable',
                // New Fields
                'analytics'            => 'nullable|string|max:255',
                'functional'           => 'nullable|string|max:255',
                'targeting'            => 'nullable|string|max:255',
                'notes'                => 'nullable|string',

                'addresses'             => 'nullable|array',
                'addresses.*.id'        => 'nullable|exists:customer_addresses,id',
                'addresses.*.addressLine1' => 'required|string|max:255',
                'addresses.*.addressLine2' => 'nullable|string|max:255',
                'addresses.*.city'         => 'nullable|string|max:100',
                'addresses.*.state'        => 'nullable|string|max:100',
                'addresses.*.zip'          => 'nullable|string|max:20',
                'addresses.*.country'      => 'nullable|string|max:100',
            ]);

            if (!$isStorefront && ($problem = $this->resolveCustomerGroup($validated, $request, $storeId, false))) {
                return $problem;
            }

            $map = [
                'firstName' => 'first_name',
                'lastName' => 'last_name',
                'companyName' => 'company_name',
                'customerGroup' => 'customer_group',
                'storeCredit' => 'store_credit',
                'taxExemptCode' => 'tax_exempt_code',
                'receiveReviewEmails' => 'receive_review_emails',
                'forcePasswordReset'  => 'force_password_reset',
            ];

            foreach ($map as $k => $v) {
                if (isset($validated[$k])) {
                    $validated[$v] = $validated[$k];
                    unset($validated[$k]);
                }
            }

            $rawPassword = $validated['password'] ?? null;
            $currentPassword = $validated['currentPassword'] ?? null;
            unset($validated['password'], $validated['currentPassword']);

            // A shopper must prove the current password before changing it
            // (checked before anything is written).
            if ($isStorefront && $rawPassword && !Hash::check((string) $currentPassword, (string) $shopper->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Current password is incorrect.',
                ], 403);
            }

            $addresses = $validated['addresses'] ?? [];
            unset($validated['addresses']);

            $flatAddress = $validated['address'] ?? null;
            unset($validated['address']);

            $logCustomerBefore = $customer->getAttributes();

            $customer->update($validated);

            // Flat address handle karo
            if ($flatAddress) {
                $customer->update(['address' => $flatAddress]);

                $existingAddress = $customer->addresses()->first();
                if ($existingAddress) {
                    $existingAddress->update([
                        'address_line_1' => $flatAddress,
                        'state'          => $validated['state'] ?? $existingAddress->state,
                        'country'        => $validated['country'] ?? $existingAddress->country,
                    ]);
                } else {
                    $customer->addresses()->create([
                        'address_line_1' => $flatAddress,
                        'address_line_2' => null,
                        'city'           => null,
                        'state'          => $validated['state'] ?? null,
                        'zip'            => null,
                        'country'        => $validated['country'] ?? null,
                    ]);
                }
            }

            // Multiple addresses array se update ya create karo
            foreach ($addresses as $addr) {
                if (!empty($addr['id'])) {
                    $addressModel = $customer->addresses()->find($addr['id']);
                    if ($addressModel) {
                        $addressModel->update([
                            'address_line_1' => $addr['addressLine1'] ?? null,
                            'address_line_2' => $addr['addressLine2'] ?? null,
                            'city'           => $addr['city'] ?? null,
                            'state'          => $addr['state'] ?? null,
                            'zip'            => $addr['zip'] ?? null,
                            'country'        => $addr['country'] ?? null,
                        ]);
                    }
                } else {
                    $customer->addresses()->create([
                        'address_line_1' => $addr['addressLine1'] ?? null,
                        'address_line_2' => $addr['addressLine2'] ?? null,
                        'city'           => $addr['city'] ?? null,
                        'state'          => $addr['state'] ?? null,
                        'zip'            => $addr['zip'] ?? null,
                        'country'        => $addr['country'] ?? null,
                    ]);
                }
            }

            // Update user if exists
            $user = $customer->user;
            if ($user) {
                $userUpdate = ['name' => trim($customer->first_name . ' ' . $customer->last_name)];
                if (isset($validated['email'])) {
                    $userUpdate['email'] = $validated['email'];
                }
                if ($rawPassword) {
                    $userUpdate['password'] = Hash::make($rawPassword);
                }
                $user->update($userUpdate);

                // A shopper's password change signs out their other sessions
                // (the token of this request stays valid).
                if ($isStorefront && $rawPassword) {
                    $this->revokeOtherTokens($user, $shopper);
                }
            }

            $customer = Customer::with('addresses')->find($customer->id);

            // ===================== STAFF LOG: CUSTOMER UPDATED =====================
            // Skipped automatically when the storefront customer edits their own profile (userRole 2).
            $logChanges = \App\Services\StoreLogService::diff($logCustomerBefore, $customer->getAttributes(), ['updated_at', 'created_at', 'password', 'remember_token']);
            if (!empty($addresses)) {
                $logChanges['addresses'] = ['old' => null, 'new' => 'updated'];
            }
            if ($rawPassword) {
                $logChanges['password'] = ['old' => null, 'new' => 'changed']; // never log the value
            }
            if (!empty($logChanges)) {
                \App\Services\StoreLogService::staffAction(
                    'Customer ' . $this->customerLogLabel($customer) . ' updated | Changes: ' . implode(', ', array_keys($logChanges)),
                    'customer_update',
                    'Customer',
                    $customer->id,
                    array_map(fn ($c) => $c['old'], $logChanges),
                    array_map(fn ($c) => $c['new'], $logChanges),
                    (int) $storeId
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Customer updated successfully',
                'data' => new CustomerResource($customer)
            ]);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function updateAccount(Request $request)
    {
        try {
            $user = auth()->user(); // logged-in user
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $customer = $user->customer; // associated customer
            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer record not found.'
                ], 404);
            }

            // Validation
            $validated = $request->validate([
                'firstName'        => 'nullable|string|max:255',
                'lastName'         => 'nullable|string|max:255',
                'email'            => [
                    'nullable',
                    'email',
                    Rule::unique('users')->ignore($user->id),
                ],
                'phone'            => 'nullable|string|max:20',
                'companyName'      => 'nullable|string|max:255',
                // Only verified against the stored hash, never length-checked:
                // customers whose existing password is shorter can still change it.
                'currentPassword'  => 'nullable|required_with:password|string',
                // Same rule as every new customer password: at least 8 characters.
                'password'         => 'nullable|string|min:8|confirmed',
            ]);

            // For the "Account Settings Edited" email: what changed, and the
            // address the account had before (security notice goes there).
            $previousEmail = $user->email;
            $changed = [];
            if (!empty($validated['email']) && $validated['email'] !== $user->email) {
                $changed[] = 'Email';
            }
            if (!empty($validated['password'])) {
                $changed[] = 'Password';
            }
            if ((isset($validated['firstName']) && $validated['firstName'] !== $customer->first_name)
                || (isset($validated['lastName']) && $validated['lastName'] !== $customer->last_name)) {
                $changed[] = 'Name';
            }
            if (isset($validated['phone']) && $validated['phone'] !== $customer->phone) {
                $changed[] = 'Phone';
            }
            if (isset($validated['companyName']) && $validated['companyName'] !== $customer->company_name) {
                $changed[] = 'Company';
            }

            // Password check
            if (!empty($validated['password'])) {
                if (!Hash::check($validated['currentPassword'], $user->password)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Current password is incorrect.'
                    ], 403);
                }
                $user->password = Hash::make($validated['password']);
            }

            // Update user email, and the customer record's email with it
            // (orders, emails and the dashboard read customers.email).
            if (!empty($validated['email'])) {
                $user->email = $validated['email'];
                $customer->email = $validated['email'];
            }

            // Update customer fields
            $customer->first_name   = $validated['firstName'] ?? $customer->first_name;
            $customer->last_name    = $validated['lastName'] ?? $customer->last_name;
            $customer->company_name = $validated['companyName'] ?? $customer->company_name;
            $customer->phone        = $validated['phone'] ?? $customer->phone;
            $customer->save();

            // Sync name to User table
            $user->name = trim($customer->first_name . ' ' . $customer->last_name);
            $user->save();

            // A password change signs out the customer's other sessions
            // (the token of this request stays valid).
            if (!empty($validated['password'])) {
                $this->revokeOtherTokens($user, $user);
            }

            // "Account Settings Edited" notice (only when the store's template is
            // enabled and live; never blocks the update).
            if ($changed) {
                $emailStoreId = $user->store_id ?? current_store_id();
                $emailService = app(\App\Services\TransactionalEmailService::class);
                $emailService->sendTemplateOnly(
                    $emailStoreId,
                    'account_settings_edited',
                    $previousEmail,
                    fn() => $emailService->storeContext($emailStoreId) + [
                        'customer' => \App\Services\TransactionalEmailContext::customer(
                            $customer->first_name,
                            $previousEmail,
                            $user->name
                        ),
                        'account'  => ['changes' => implode(', ', $changed)],
                    ]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Account updated successfully.',
                'customer' => new CustomerResource($customer),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // public function myOrders(Request $request)
    // {
    //     try {
    //         $user = auth()->user(); // Logged-in user
    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'User not authenticated.'
    //             ], 401);
    //         }

    //         $customer = $user->customer; // Associated customer
    //         if (!$customer) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Customer record not found.'
    //             ], 404);
    //         }

    //         // Fetch orders of logged-in customer
    //         $orders = Order::where('customer_id', $customer->id)
    //                         ->orderBy('created_at', 'desc')
    //                         ->get();

    //         return response()->json([
    //             'status' => true,
    //             'orders' => OrderResource::collection($orders),
    //         ], 200);

    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }


    // public function myOrders(Request $request)
    // {
    //     try {
    //         $user = auth()->user();
    //         if (!$user) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not authenticated.'
    //             ], 401);
    //         }

    //         $orders = Order::with([
    //             'items.product.images',
    //             'returnRequest',
    //         ])
    //             ->where('user_id', $user->id)
    //             ->orderBy('created_at', 'desc')
    //             ->get();

    //         // Remove product-less items
    //         $orders->each(function ($order) {
    //             $order->setRelation(
    //                 'items',
    //                 $order->items->filter(fn($item) => $item->product !== null)->values()
    //             );
    //         });

    //         $result = [];
    //         foreach ($orders as $order) {
    //             try {
    //                 $result[] = (new MyOrderResource($order))->resolve();
    //             } catch (\Throwable $e) {
    //                 // yeh order skip — baqi orders chalte rahein
    //                 continue;
    //             }
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'orders' => $result,
    //         ], 200);
    //     } catch (\Throwable $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Unable to load orders right now. Please try again.'
    //         ], 500);
    //     }
    // }


    public function myOrders(Request $request)
    {
        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            // Only this store's shopper: a token of another store's user
            // matches no order (orders are also scoped to the store).
            $shopper = \App\Support\StorefrontOrderAccess::shopper($request, current_store_id());

            $query = Order::with([
                'items.product.images',
                'returnRequest',
                // The saved shipping rate (MyOrderResource shippingCharge / handlingFee).
                'billingInformation',
            ])
                ->where('store_id', current_store_id())
                ->where('user_id', (int) optional($shopper)->id);

            if ($request->has('isDraft')) {
                $isDraft = filter_var(
                    $request->query('isDraft'),
                    FILTER_VALIDATE_BOOLEAN,
                    FILTER_NULL_ON_FAILURE
                );

                if ($isDraft !== null) {
                    $query->where('is_draft', $isDraft ? 1 : 0);
                } else {
                    $query->where('is_draft', 0);
                }
            } else {
                $query->where('is_draft', 0);
            }

            $orders = $query
                ->orderBy('created_at', 'desc')
                ->get();

            // Remove product-less items
            $orders->each(function ($order) {
                $order->setRelation(
                    'items',
                    $order->items
                        // Custom products (no catalog product) are kept.
                        ->filter(fn($item) => $item->product !== null || $item->isCustomLine())
                        ->values()
                );
            });

            // ===== LOAD CALCULATIONS FOR ALL ORDERS =====
            $orderNumbers = $orders->pluck('order_number')->filter()->values();
            // order_id is an integer column ("0004" is stored as 4): match it
            // to order_number by the same key, newest row first.
            $calculations = \App\Models\OrderCalculation::whereIn('order_id', $orderNumbers)
                ->where('store_id', current_store_id())
                ->orderByDesc('id')
                ->get()
                ->groupBy(fn ($calculation) => \App\Services\OrderCalculationRecorder::orderNumberKey($calculation->order_id))
                ->map->first();
            // ============================================

            // Return settings are read once for the whole list.
            $returnService  = app(\App\Services\Refunds\OrderReturnService::class);
            $returnSettings = $returnService->settings((int) current_store_id());

            $result = [];

            foreach ($orders as $order) {
                try {
                    $resource = (new MyOrderResource($order))->resolve();

                    // calculatedAmount add karo
                    $calc = $calculations->get(\App\Services\OrderCalculationRecorder::orderNumberKey($order->order_number));
                    // The order's current total, also after a dashboard edit.
                    $resource['amountDecimal'] = \App\Support\OrderMoney::currentTotal($order, $calc?->amount_decimal);

                    // camelCase orderNumber / totalAmount replace the resource's
                    // snake_case order_number / total_amount (no duplicates);
                    // ISO-8601 copies of the dates are added.
                    unset($resource['order_number'], $resource['total_amount']);
                    $resource['orderNumber']  = $order->order_number;
                    // At the order currency's configured precision.
                    $resource['totalAmount']  = \App\Support\OrderMoney::like($order->total_amount, \App\Support\OrderMoney::decimalsFor($order));
                    $resource['isDraft']      = (bool) $order->is_draft;
                    $resource['createdAtIso'] = \App\Support\StorefrontOrderAccess::iso($order->created_at);
                    $resource['updatedAtIso'] = \App\Support\StorefrontOrderAccess::iso($order->updated_at);
                    if (is_array($resource['returnRequest'] ?? null) && $order->returnRequest) {
                        $resource['returnRequest']['createdAtIso'] = \App\Support\StorefrontOrderAccess::iso($order->returnRequest->created_at);
                    }

                    // Store return settings + order status (Shipped / Completed).
                    $notReturnableReason = $returnService->settingsAndStatusReason($order, $returnSettings);
                    $resource['isReturnable']        = $notReturnableReason === null;
                    $resource['notReturnableReason'] = $notReturnableReason;

                    $result[] = $resource;
                } catch (\Throwable $e) {
                    continue;
                }
            }

            return response()->json([
                'status' => true,
                'orders' => $result,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Unable to load orders right now. Please try again.'
            ], 500);
        }
    }

    /**
     * "Ali Khan (ali@example.com) (ID: 12)" — label used in staff action log entries.
     */
    private function customerLogLabel(Customer $customer): string
    {
        $name = trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? ''));

        return trim($name . ($customer->email ? ' (' . $customer->email . ')' : '')) . ' (ID: ' . $customer->id . ')';
    }

    private function logCustomerDeleted(Customer $customer, int $storeId): void
    {
        \App\Services\StoreLogService::staffAction(
            'Customer ' . $this->customerLogLabel($customer) . ' deleted',
            'customer_delete',
            'Customer',
            $customer->id,
            ['first_name' => $customer->first_name, 'last_name' => $customer->last_name, 'email' => $customer->email],
            null,
            $storeId
        );
    }

    public function destroy(Request $request, $id = null)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            // 🔹 Single delete
            if ($id) {
                $customer = Customer::where('store_id', $storeId)->findOrFail($id);

                // 🧨 Delete linked user if exists
                if ($customer->user) {
                    $customer->user->delete();
                }

                $customer->delete();

                $this->logCustomerDeleted($customer, (int) $storeId);

                return response()->json([
                    'status' => true,
                    'message' => 'Customer deleted.',
                    'deletedIds' => [$id]
                ]);
            }

            // 🔹 Bulk delete
            $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'exists:customers,id'
            ]);

            $deleted = [];
            $failed = [];

            foreach ($request->ids as $cid) {
                try {
                    $customer = Customer::where('store_id', $storeId)->findOrFail($cid);

                    // 🧨 Delete linked user if exists
                    if ($customer->user) {
                        $customer->user->delete();
                    }

                    $customer->delete();
                    $deleted[] = $cid;

                    $this->logCustomerDeleted($customer, (int) $storeId);
                } catch (Exception $e) {
                    $failed[] = ['id' => $cid, 'error' => $e->getMessage()];
                }
            }

            $message = count($deleted) === 1
                ? 'Customer deleted.'
                : 'Customers deleted.';

            return response()->json([
                'status' => true,
                'message' => $message,
                'deletedIds' => $deleted,
                'failed' => $failed
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function importCSV(Request $request)
    {
        try {
            $request->validate([
                'file' => 'required|file|mimes:xlsx,xls,csv,txt'
            ]);

            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected.'], 400);
            }

            // This import loads the whole file in the request: check its
            // size, rows and columns first without loading it (IC-04).
            $file = $request->file('file');
            $limits = \App\Support\ImportLimits::for('customers');
            $limitError = $limits->fileSizeError((int) $file->getSize());
            if ($limitError === null) {
                $dimensions = \App\Support\ImportRowCounter::inspectOrNull(
                    $file->getRealPath(),
                    $file->getClientOriginalExtension()
                );
                $limitError = $dimensions !== null ? $limits->dimensionsError($dimensions) : null;
            }
            if ($limitError !== null) {
                return response()->json(['error' => $limitError], 422);
            }

            $customerImport = new CustomerImport($storeId);
            Excel::import($customerImport, $file);

            // Staff action log (BigCommerce: "Imported 4 customers").
            $importedCount = $customerImport->importedRows;
            \App\Services\StoreLogService::staffAction(
                'Imported ' . $importedCount . ' ' . ($importedCount === 1 ? 'customer' : 'customers'),
                'customer_import',
                'Customer',
                null,
                null,
                ['imported' => $importedCount, 'fileName' => $file->getClientOriginalName()]
            );

            return response()->json([
                'status' => true,
                'message' => 'Customers imported successfully.'
            ]);
        } catch (\Maatwebsite\Excel\Validators\ValidationException $e) {
            // The import is all-or-nothing: rows with errors stop it, so nothing was imported.
            $failedRows = collect($e->failures())->map(fn ($failure) => $failure->row())->unique()->count();
            \App\Services\StoreLogService::staffAction(
                'Customer import failed: 0 customers imported (' . $failedRows . ' '
                    . ($failedRows === 1 ? 'row' : 'rows') . ' with errors)',
                'customer_import_failed',
                'Customer',
                null,
                null,
                ['imported' => 0, 'failedRows' => $failedRows, 'fileName' => $request->file('file')?->getClientOriginalName()]
            );

            return response()->json([
                'error' => 'Validation failed.',
                'failures' => $e->failures()
            ], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // public function exportCSV(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         // Optional: customer_ids array se specific customers export karo
    //         $customerIds = $request->input('customer_ids', []);

    //         $query = Customer::where('store_id', $storeId);

    //         if (!empty($customerIds) && is_array($customerIds)) {
    //             $customerIds = array_filter(array_map('intval', $customerIds));
    //             $query->whereIn('id', $customerIds);
    //         }

    //         $total = $query->count();

    //         if ($total === 0) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => empty($customerIds)
    //                     ? 'No customers found to export.'
    //                     : 'No customers found for the given IDs.'
    //             ], 404);
    //         }

    //         return response()->streamDownload(function () use ($storeId, $customerIds) {
    //             set_time_limit(0);
    //             ini_set('memory_limit', '512M');
    //             \DB::disableQueryLog();

    //             $exporter = new CustomerExport();
    //             $handle   = fopen('php://output', 'w');

    //             fputcsv($handle, $exporter->headings());

    //             $exportQuery = Customer::query()
    //                 ->where('store_id', $storeId)
    //                 ->orderBy('id');

    //             // Sirf selected IDs pe filter
    //             if (!empty($customerIds) && is_array($customerIds)) {
    //                 $exportQuery->whereIn('id', $customerIds);
    //             }

    //             $exportQuery->chunkById(200, function ($customers) use ($handle, $exporter) {
    //                 foreach ($customers as $customer) {
    //                     fputcsv($handle, $exporter->map($customer));
    //                 }

    //                 unset($customers);

    //                 if (ob_get_level() > 0) {
    //                     ob_flush();
    //                 }
    //                 flush();
    //             });

    //             fclose($handle);
    //         }, 'customers.csv', [
    //             'Content-Type' => 'text/csv',
    //             'total-rows' => $total,
    //             'Access-Control-Expose-Headers' => 'total-rows',
    //         ]);
    //     } catch (\Throwable $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Export failed: ' . $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function exportCSV(Request $request)
    {
        $storeId = null;
        $filePath = null;
        $handle = null;

        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            // File format: csv (default, unchanged) or xml (BigCommerce
            // Export > File format offers CSV and XML).
            $format = strtolower(trim((string) $request->input('format', 'csv')));
            if (!in_array($format, ['csv', 'xml'], true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'format must be csv or xml.',
                ], 422);
            }

            // Normalize optional customer IDs.
            $customerIds = $request->input('customer_ids', []);

            if (!is_array($customerIds)) {
                return response()->json([
                    'status' => false,
                    'message' => 'customer_ids must be an array.',
                ], 422);
            }

            $customerIds = array_values(array_unique(array_filter(
                array_map('intval', $customerIds),
                fn($id) => $id > 0
            )));

            // Count matching customers while the tenant connection is active.
            $query = Customer::query()->where('store_id', $storeId);

            if (!empty($customerIds)) {
                $query->whereIn('id', $customerIds);
            }

            $total = $query->count();

            if ($total === 0) {
                return response()->json([
                    'status' => false,
                    'message' => empty($customerIds)
                        ? 'No customers found to export.'
                        : 'No customers found for the given IDs.',
                ], 404);
            }

            set_time_limit(0);
            ini_set('memory_limit', '512M');

            \DB::disableQueryLog();

            // Create a temporary CSV file instead of using php://output.
            $filePath = tempnam(sys_get_temp_dir(), 'customers_export_');

            if ($filePath === false) {
                throw new \RuntimeException(
                    'Unable to create temporary export file.'
                );
            }

            $handle = fopen($filePath, 'wb');

            if ($handle === false) {
                throw new \RuntimeException(
                    'Unable to open temporary export file.'
                );
            }

            $exporter = new \App\Exports\CustomerExport();
            $headings = $exporter->headings();

            // XML: the same columns and values as the CSV, one <customer>
            // element per row, each column as an element named after its
            // heading (Customer ID -> <Customer_ID>).
            $xmlTags = array_map(
                fn ($heading) => trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) $heading), '_'),
                $headings
            );

            if ($format === 'xml') {
                fwrite($handle, '<?xml version="1.0" encoding="UTF-8"?>' . "\n<customers>\n");
            } else {
                // Write CSV headings.
                fputcsv($handle, $headings);
            }

            $exportQuery = Customer::query()
                ->where('store_id', $storeId)
                ->orderBy('id');

            if (!empty($customerIds)) {
                $exportQuery->whereIn('id', $customerIds);
            }

            // Process customers in chunks while the tenant DB is connected.
            $exportQuery->chunkById(200, function ($customers) use (
                $handle,
                $exporter,
                $format,
                $xmlTags
            ) {
                foreach ($customers as $customer) {
                    $row = $exporter->map($customer);
                    if ($format === 'xml') {
                        $xml = "  <customer>\n";
                        foreach ($xmlTags as $index => $tag) {
                            $value = htmlspecialchars((string) ($row[$index] ?? ''), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                            $xml .= "    <{$tag}>{$value}</{$tag}>\n";
                        }
                        fwrite($handle, $xml . "  </customer>\n");
                    } else {
                        fputcsv($handle, $row);
                    }
                }

                unset($customers);
            });

            if ($format === 'xml') {
                fwrite($handle, "</customers>\n");
            }

            fclose($handle);
            $handle = null;

            // Staff action log (BigCommerce: "Export data downloaded for Customers").
            \App\Services\StoreLogService::staffAction(
                'Export data downloaded for Customers',
                'customer_export',
                'Customer',
                null,
                null,
                ['exported' => $total, 'selectedOnly' => !empty($customerIds), 'format' => $format]
            );

            // The file is complete. It is now safe for tenant middleware
            // to disconnect before the file is sent to the client.
            return response()
                ->download($filePath, $format === 'xml' ? 'customers.xml' : 'customers.csv', [
                    'Content-Type' => $format === 'xml' ? 'application/xml; charset=UTF-8' : 'text/csv; charset=UTF-8',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                    'Pragma' => 'no-cache',
                    'X-Total-Rows' => (string) $total,
                    'Access-Control-Expose-Headers' => 'X-Total-Rows',
                ])
                ->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if ($filePath && is_file($filePath)) {
                @unlink($filePath);
            }

            \Log::error('Customer CSV export failed', [
                'store_id' => $storeId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Customer export failed. Please try again.',
            ], 500);
        }
    }

    public function search(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['error' => 'Store not selected or token invalid.'], 400);
        }

        $q = $request->input('query');

        if (!$q || strlen($q) < 2) {
            return response()->json(['error' => 'Search query too short.'], 422);
        }

        $results = Customer::where('store_id', $storeId)
            ->where(function ($qBuilder) use ($q) {
                $qBuilder->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%");
            })
            ->limit(10)
            ->get();

        return response()->json([
            'status' => true,
            'data' => CustomerResource::collection($results)
        ]);
    }

    public function advancedSearch(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $query = Customer::where('store_id', $storeId)
                ->withCount(['orders as total_orders' => function ($q) {
                    $q->where('is_draft', 0);
                }]);

            if ($request->filled('searchKeywords')) {
                $search = $request->input('searchKeywords');
                $query->where(function ($q) use ($search) {
                    $q->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('customer_group', 'like', "%{$search}%")
                        ->orWhere('company_name', 'like', "%{$search}%");
                });
            }

            if ($request->filled('startsWith')) {
                $query->where('first_name', 'like', $request->input('startsWith') . '%');
            }

            if ($request->filled('phone')) {
                $query->where('phone', 'like', "%{$request->input('phone')}%");
            }

            if ($request->filled('country')) {
                $query->where('country', $request->input('country'));
            }

            if ($request->filled('stateProvince')) {
                $query->where('state', $request->input('stateProvince'));
            }

            if ($request->filled('customerIdFrom')) {
                $query->where('id', '>=', $request->input('customerIdFrom'));
            }

            if ($request->filled('customerIdTo')) {
                $query->where('id', '<=', $request->input('customerIdTo'));
            }

            if ($request->filled('creditFrom')) {
                $query->where('store_credit', '>=', $request->input('creditFrom'));
            }

            if ($request->filled('creditTo')) {
                $query->where('store_credit', '<=', $request->input('creditTo'));
            }

            if ($request->filled('customerGroup')) {
                $query->where('customer_group', $request->input('customerGroup'));
            }

            // dateJoined (BigCommerce "Date joined") and orderCountFrom /
            // orderCountTo (BigCommerce "Number of orders").
            if ($problem = $this->applyJoinedAndOrderCountFilters($query, $request)) {
                return $problem;
            }

            $sortField = $request->input('sortBy', 'id');
            $sortOrder = $request->input('sortOrder', 'asc');
            $query->orderBy($sortField, $sortOrder);

            $pageSize  = $request->input('pageSize', 50);
            $customers = $query->paginate($pageSize);

            $items = $customers->getCollection();
            $data  = collect(CustomerResource::collection($items)->resolve())
                ->map(function ($row) use ($items) {
                    $customer = $items->firstWhere('id', $row['id']);

                    $row['totalOrders'] = (int) ($customer->total_orders ?? 0);
                    $row['joinDate']    = \App\Support\StoreFormat::date($customer->created_at, $customer->store_id);

                    return $row;
                })
                ->values();

            return response()->json([
                'status'  => true,
                'message' => 'Advanced search result.',
                'data'    => $data,
                'pagination' => [
                    'total'    => $customers->total(),
                    'page'     => $customers->currentPage(),
                    'pageSize' => $customers->perPage(),
                    'lastPage' => $customers->lastPage()
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function deleteMyAddress(Request $request, $addressId)
    {
        try {
            $user = auth()->user();
            if (!$user || !$user->customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated or customer not found.'
                ], 401);
            }

            $customer = $user->customer;

            // Find the address that belongs to this customer
            $address = $customer->addresses()->findOrFail($addressId);

            $address->delete();

            return response()->json([
                'status' => true,
                'message' => 'Address deleted successfully.',
                'deletedId' => $addressId
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function getMyAddresses(Request $request)
    {

        try {
            $user = auth()->user();
            if (!$user || !$user->customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated or customer not found.'
                ], 401);
            }

            $customer = $user->customer;

            $addresses = $customer->addresses()->get()->map(function ($address) use ($customer) {
                return [
                    'addressId'      => $address->id,
                    'addressLine1'   => $address->address_line_1,
                    'addressLine2'   => $address->address_line_2,
                    'city'           => $address->city,
                    'country'          => $address->country,
                    'state'          => $address->state,
                    'zip'            => $address->zip,
                    // Account holder's name (kept); the address's own name is firstName/lastName.
                    'customerName'   => $customer->first_name . ' ' . $customer->last_name,
                    // Same keys as customer-address/store|update|list (additive).
                    'id'             => $address->id,
                    'firstName'      => $address->first_name,
                    'lastName'       => $address->last_name,
                    'companyName'    => $address->company_name,
                    'phoneNumber'    => $address->phone_number,
                    'isDefault'      => (bool) $address->is_default,
                    // Residential | Commercial.
                    'addressType'    => $address->type,
                ];
            });

            return response()->json([
                'status' => true,
                'addresses' => $addresses
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete every Sanctum token of $user except the one $requestUser is
     * authenticated with (used after a self-service password change).
     */
    private function revokeOtherTokens($user, $requestUser): void
    {
        $currentToken = $requestUser?->currentAccessToken();
        $currentTokenId = $currentToken instanceof \Illuminate\Database\Eloquent\Model ? $currentToken->getKey() : null;

        $user->tokens()
            ->when($currentTokenId, fn ($query) => $query->whereKeyNot($currentTokenId))
            ->delete();
    }

    /**
     * Customer list filters as BigCommerce's "Filters" panel:
     *  - dateJoined: last_24_hours, last_7_days, last_30_days, today,
     *    yesterday, and (new) this_month, this_year, custom with
     *    dateJoinedFrom / dateJoinedTo (Y-m-d, store days, both optional);
     *  - (new) orderCountFrom / orderCountTo: the number of placed orders.
     * Days are the store's (localization timezone), queried as UTC.
     *
     * @return \Illuminate\Http\JsonResponse|null a 422 for an invalid filter
     */
    /**
     * The customer's group from customerGroupId (Customer Groups dropdown)
     * or customerGroup (a name, as before). A new customer without either
     * joins the "default group for new customers" (BigCommerce). Sets
     * $validated['customer_group']; returns a 422 for an unknown id.
     */
    private function resolveCustomerGroup(array &$validated, Request $request, int $storeId, bool $isNew): ?\Illuminate\Http\JsonResponse
    {
        $groups = \App\Services\Customers\CustomerGroups::class;
        if (array_key_exists('customerGroupId', $validated)) {
            $groupId = $validated['customerGroupId'];
            unset($validated['customerGroupId'], $validated['customerGroup']);
            if ($groupId === null) {
                $validated['customer_group'] = null;

                return null;
            }
            $group = $groups::installed()
                ? \App\Models\CustomerGroup::query()->where('store_id', $storeId)->find((int) $groupId)
                : null;
            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The selected customer group does not exist.',
                    'errors'  => ['customerGroupId' => ['The selected customer group does not exist.']],
                ], 422);
            }
            $validated['customer_group'] = $group->name;

            return null;
        }

        $name = trim((string) ($validated['customerGroup'] ?? ''));
        if ($name !== '') {
            $groups::ensure($storeId, $name);
        } elseif ($isNew && !$request->exists('customerGroup') && !$request->exists('customer_group')) {
            $default = $groups::defaultName($storeId);
            if ($default !== null) {
                $validated['customer_group'] = $default;
            }
        }

        return null;
    }

    private function applyJoinedAndOrderCountFilters($query, Request $request): ?\Illuminate\Http\JsonResponse
    {
        $invalid = fn (string $message) => response()->json(['status' => false, 'message' => $message], 422);

        if ($request->filled('dateJoined')) {
            $localization = app(\App\Services\StoreLocalization::class);
            $localNow = $localization->now($localization->currentStoreId());
            switch ($request->input('dateJoined')) {
                case 'last_24_hours':
                    $query->where('created_at', '>=', now()->subHours(24));
                    break;
                case 'last_7_days':
                    $query->where('created_at', '>=', $localNow->copy()->subDays(7)->startOfDay()->utc());
                    break;
                case 'last_30_days':
                    $query->where('created_at', '>=', $localNow->copy()->subDays(30)->startOfDay()->utc());
                    break;
                case 'today':
                    $query->whereBetween('created_at', $localization->utcRange($localNow->copy()->startOfDay(), $localNow->copy()->endOfDay()));
                    break;
                case 'yesterday':
                    $query->whereBetween('created_at', $localization->utcRange($localNow->copy()->subDay()->startOfDay(), $localNow->copy()->subDay()->endOfDay()));
                    break;
                case 'this_month':
                    $query->whereBetween('created_at', $localization->utcRange($localNow->copy()->startOfMonth(), $localNow->copy()->endOfDay()));
                    break;
                case 'this_year':
                    $query->whereBetween('created_at', $localization->utcRange($localNow->copy()->startOfYear(), $localNow->copy()->endOfDay()));
                    break;
                case 'custom':
                    $days = [];
                    foreach (['dateJoinedFrom', 'dateJoinedTo'] as $key) {
                        $value = trim((string) $request->input($key));
                        if ($value === '') {
                            continue;
                        }
                        try {
                            $days[$key] = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $value, $localNow->getTimezone());
                        } catch (\Throwable) {
                            $days[$key] = false;
                        }
                        if (!$days[$key] || $days[$key]->format('Y-m-d') !== $value) {
                            return $invalid("{$key} must be a date (YYYY-MM-DD).");
                        }
                    }
                    if ($days === []) {
                        return $invalid('Send dateJoinedFrom and/or dateJoinedTo with dateJoined=custom.');
                    }
                    if (isset($days['dateJoinedFrom'], $days['dateJoinedTo']) && $days['dateJoinedFrom']->gt($days['dateJoinedTo'])) {
                        return $invalid('dateJoinedFrom must be on or before dateJoinedTo.');
                    }
                    if (isset($days['dateJoinedFrom'])) {
                        $query->where('created_at', '>=', $days['dateJoinedFrom']->copy()->startOfDay()->utc());
                    }
                    if (isset($days['dateJoinedTo'])) {
                        $query->where('created_at', '<=', $days['dateJoinedTo']->copy()->endOfDay()->utc());
                    }
                    break;
                default:
                    return $invalid('Invalid date filter.');
            }
        }

        $counts = [];
        foreach (['orderCountFrom' => '>=', 'orderCountTo' => '<='] as $key => $operator) {
            if (!$request->filled($key)) {
                continue;
            }
            $value = $request->input($key);
            if (!is_numeric($value) || (int) $value != $value || (int) $value < 0) {
                return $invalid("{$key} must be a whole number of 0 or more.");
            }
            $counts[$key] = (int) $value;
        }
        if (isset($counts['orderCountFrom'], $counts['orderCountTo']) && $counts['orderCountFrom'] > $counts['orderCountTo']) {
            return $invalid('orderCountFrom must not be greater than orderCountTo.');
        }
        foreach (['orderCountFrom' => '>=', 'orderCountTo' => '<='] as $key => $operator) {
            if (isset($counts[$key])) {
                // Placed orders only (drafts are not counted), as the Orders column.
                $query->whereRaw(
                    "(select count(*) from orders where orders.customer_id = customers.id and orders.is_draft = 0) {$operator} ?",
                    [$counts[$key]]
                );
            }
        }

        return null;
    }
}

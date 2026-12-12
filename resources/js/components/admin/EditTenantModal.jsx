import React from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import toast from 'react-hot-toast';
import Modal from '../ui/Modal';
import { adminAPI, apiErrorMessage } from '../../services/api';

const TEXT_FIELDS = ['name', 'email', 'phone', 'address', 'payment_mode', 'commission_rate', 'tax_rate', 'max_users', 'authorized_wifi_ip'];
const CREDENTIAL_FIELDS = [
    'payment_sslcommerz_store_id',
    'payment_sslcommerz_store_password',
    'payment_bkash_app_key',
    'payment_bkash_app_secret',
    'payment_bkash_username',
    'payment_bkash_password',
];
const CLEARABLE_FIELDS = ['phone', 'address', 'authorized_wifi_ip'];

function isValidIpList(value) {
    const normalized = value.trim();
    if (!normalized) return true;

    return normalized.split(',').every((item) => {
        const ip = item.trim();
        if (!ip) return false;

        const ipv4 = ip.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);
        if (ipv4) return ipv4.slice(1).every((part) => Number(part) <= 255);

        return ip.includes(':') && /^[0-9a-fA-F:.]+$/.test(ip);
    });
}

export default function EditTenantModal({ tenant, isOpen, onClose }) {
    const queryClient = useQueryClient();

    const updateMutation = useMutation({
        mutationFn: (formData) => adminAPI.tenants.updateForm(tenant.id, formData),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin-tenants'] });
            queryClient.invalidateQueries({ queryKey: ['admin-tenant-stats'] });
            toast.success('Tenant updated');
            onClose();
        },
        onError: (err) => toast.error(apiErrorMessage(err, 'Failed to update tenant')),
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        const wifiInput = e.target.elements.authorized_wifi_ip;
        if (!isValidIpList(wifiInput?.value || '')) {
            wifiInput.setCustomValidity('Enter valid IPv4 or IPv6 addresses separated by commas.');
            wifiInput.reportValidity();
            return;
        }
        wifiInput?.setCustomValidity('');

        const form = new FormData(e.target);
        const formData = new FormData();

        TEXT_FIELDS.forEach((field) => {
            const value = form.get(field) ?? '';
            // Blank optional text fields are sent so they can be cleared; blank numbers are skipped
            if (value !== '' || CLEARABLE_FIELDS.includes(field)) formData.append(field, value);
        });

        CREDENTIAL_FIELDS.forEach((field) => {
            const value = form.get(field);
            if (value) formData.append(field, value);
        });

        ['payment_sslcommerz_enabled', 'payment_sslcommerz_sandbox', 'payment_bkash_enabled', 'payment_bkash_sandbox'].forEach((field) => {
            const checkbox = e.target.elements[field];
            formData.append(field, checkbox.checked ? '1' : '0');
        });

        ['clear_sslcommerz_credentials', 'clear_bkash_credentials'].forEach((field) => {
            if (e.target.elements[field].checked) formData.append(field, '1');
        });

        const logo = form.get('logo');
        if (logo && logo.size > 0) formData.append('logo', logo);

        updateMutation.mutate(formData);
    };

    if (!tenant) return null;

    return (
        <Modal isOpen={isOpen} onClose={onClose} title={`Edit ${tenant.name}`} size="lg">
            <form key={tenant.id} onSubmit={handleSubmit} className="space-y-4">
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label className="label">Restaurant Name</label><input name="name" className="input" defaultValue={tenant.name} required /></div>
                    <div><label className="label">Email</label><input name="email" type="email" className="input" defaultValue={tenant.email} required /></div>
                </div>
                <section className="space-y-4 rounded-xl border border-gray-200 p-4">
                    <div>
                        <div className="flex items-center justify-between gap-3">
                            <h3 className="font-semibold text-gray-800">SSLCommerz</h3>
                            <span className="text-xs text-gray-500">
                                {tenant.payment_gateway_credentials?.sslcommerz ? 'Credentials configured' : 'Not configured'}
                            </span>
                        </div>
                        <label className="mt-2 flex items-center gap-2 text-sm">
                            <input name="payment_sslcommerz_enabled" type="checkbox" defaultChecked={tenant.payment_sslcommerz_enabled} />
                            Enable SSLCommerz for this restaurant
                        </label>
                        <div className="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <input name="payment_sslcommerz_store_id" className="input" placeholder="Store ID (blank keeps current)" />
                            <input name="payment_sslcommerz_store_password" type="password" className="input" placeholder="Store password (blank keeps current)" autoComplete="new-password" />
                        </div>
                        <label className="mt-3 flex items-center gap-2 text-sm">
                            <input name="payment_sslcommerz_sandbox" type="checkbox" defaultChecked={tenant.payment_sslcommerz_sandbox} />
                            Use sandbox
                        </label>
                        <label className="mt-2 flex items-center gap-2 text-sm text-red-600">
                            <input name="clear_sslcommerz_credentials" type="checkbox" />
                            Clear SSLCommerz credentials and disable it
                        </label>
                    </div>
                    <div className="border-t border-gray-200 pt-4">
                        <div className="flex items-center justify-between gap-3">
                            <h3 className="font-semibold text-gray-800">bKash</h3>
                            <span className="text-xs text-gray-500">
                                {tenant.payment_gateway_credentials?.bkash ? 'Credentials configured' : 'Not configured'}
                            </span>
                        </div>
                        <label className="mt-2 flex items-center gap-2 text-sm">
                            <input name="payment_bkash_enabled" type="checkbox" defaultChecked={tenant.payment_bkash_enabled} />
                            Enable bKash for this restaurant
                        </label>
                        <div className="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <input name="payment_bkash_app_key" className="input" placeholder="App key (blank keeps current)" />
                            <input name="payment_bkash_app_secret" type="password" className="input" placeholder="App secret (blank keeps current)" autoComplete="new-password" />
                            <input name="payment_bkash_username" className="input" placeholder="Username (blank keeps current)" />
                            <input name="payment_bkash_password" type="password" className="input" placeholder="Password (blank keeps current)" autoComplete="new-password" />
                        </div>
                        <label className="mt-3 flex items-center gap-2 text-sm">
                            <input name="payment_bkash_sandbox" type="checkbox" defaultChecked={tenant.payment_bkash_sandbox} />
                            Use sandbox
                        </label>
                        <label className="mt-2 flex items-center gap-2 text-sm text-red-600">
                            <input name="clear_bkash_credentials" type="checkbox" />
                            Clear bKash credentials and disable it
                        </label>
                    </div>
                    <p className="text-xs text-gray-500">Credentials are encrypted in storage and never returned by the API. Online checkout is disabled unless this tenant has a complete, enabled gateway.</p>
                    {tenant.payment_mode === 'platform' && (
                        <p className="text-xs text-amber-700">Online checkout remains disabled while this tenant is set to Platform Collects; tenant-owned gateway accounts are only used in Seller Collects mode.</p>
                    )}
                </section>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label className="label">Phone</label><input name="phone" className="input" defaultValue={tenant.phone || ''} /></div>
                    <div>
                        <label className="label">Payment Mode</label>
                        <select name="payment_mode" className="input" defaultValue={tenant.payment_mode || 'seller'}>
                            <option value="seller">Seller Collects</option>
                            <option value="platform">Platform Collects</option>
                        </select>
                    </div>
                </div>
                <div><label className="label">Address</label><textarea name="address" className="input" rows={2} defaultValue={tenant.address || ''} /></div>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div><label className="label">Commission %</label><input name="commission_rate" type="number" step="0.01" min="0" max="100" className="input" defaultValue={tenant.commission_rate ?? 0} /></div>
                    <div><label className="label">Tax %</label><input name="tax_rate" type="number" step="0.01" min="0" max="100" className="input" defaultValue={tenant.tax_rate ?? 0} /></div>
                    <div><label className="label">Max Users</label><input name="max_users" type="number" min="1" max="999" className="input" defaultValue={tenant.max_users ?? 5} /></div>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label className="label">Authorized WiFi IP</label>
                        <input name="authorized_wifi_ip" className="input" defaultValue={tenant.authorized_wifi_ip || ''} placeholder="Optional" />
                    </div>
                    <div>
                        <label className="label">Logo</label>
                        <input name="logo" type="file" accept="image/*" className="input" />
                    </div>
                </div>
                <div className="flex gap-3 pt-2">
                    <button type="submit" className="btn-primary" disabled={updateMutation.isPending}>
                        {updateMutation.isPending ? 'Saving...' : 'Save Changes'}
                    </button>
                    <button type="button" onClick={onClose} className="btn-secondary">Cancel</button>
                </div>
            </form>
        </Modal>
    );
}

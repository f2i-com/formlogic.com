// ── Type re-use ─────────────────────────────────────────────────────────────
import type { PackData } from '../types';

// ── Shared defaults ─────────────────────────────────────────────────────────

const defaultSettings: Record<string, unknown> = {
  presentationMode: 'both',
  defaultPresentationMode: 'focused',
  showProgressBar: true,
  allowBackNavigation: true,
  submitButtonText: 'Submit',
  notifications: { emailNotifications: false },
  isClosed: false,
};

const defaultTheme: Record<string, unknown> = {
  primaryColor: '#7c3aed',
  backgroundColor: '#ffffff',
  textColor: '#1f2937',
  fontFamily: 'Inter',
  borderRadius: 'medium',
};

// ── Pack data ───────────────────────────────────────────────────────────────

export const jobInvoicePack: PackData = {
  formatVersion: 1,
  packMeta: {
    id: 'job-invoice-management',
    name: 'Job & Invoice Management',
    description:
      'A universal job-to-quote-to-invoice-to-payment pipeline for any service business, covering clients, jobs, quotes, invoices, and payments with a live billing dashboard.',
    version: '1.0.1',
    author: 'FormLogic',
    tags: ['invoicing', 'jobs', 'quotes', 'billing', 'operations'],
  },

  // ────────────────────────────────────────────────────────────────────────
  // FORMS
  // ────────────────────────────────────────────────────────────────────────
  forms: [
    // ── 1. Client ─────────────────────────────────────────────────────────
    {
      packFormId: 'client',
      title: 'Client',
      icon: 'Building2',
      description:
        'Capture client business and contact details, billing address, and relationship start date.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'Add a Client',
          description: 'Record a new client so you can raise jobs, quotes, and invoices against them.',
          required: false,
          properties: {},
        },
        {
          id: 'business_name',
          type: 'short_text',
          label: 'Business / Client Name',
          required: true,
          properties: { placeholder: 'e.g. Acme Pty Ltd' },
        },
        {
          id: 'contact_name',
          type: 'short_text',
          label: 'Primary Contact',
          required: true,
          properties: { placeholder: 'Full name' },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email Address',
          required: true,
          properties: { placeholder: 'billing@example.com' },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone Number',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'billing_address',
          type: 'long_text',
          label: 'Billing Address',
          required: false,
          properties: { placeholder: 'Street, city, state, postcode' },
        },
        {
          id: 'client_type',
          type: 'dropdown',
          label: 'Client Type',
          required: true,
          properties: {
            options: [
              { id: 'residential', label: 'Residential', value: 'residential' },
              { id: 'commercial', label: 'Commercial', value: 'commercial' },
              { id: 'government', label: 'Government', value: 'government' },
              { id: 'non-profit', label: 'Non-Profit', value: 'non-profit' },
            ],
          },
        },
        {
          id: 'client_since',
          type: 'date',
          label: 'Client Since',
          required: false,
          properties: {},
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Anything worth remembering about this client' },
        },
      ],
      customScreen: {
        enabled: true,
        allowNewResponses: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Total clients', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:client', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Client types', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:client', viz: 'kpi', measure: { fn: 'countDistinct', field: 'client_type' } } },
            { id: 'c1', title: 'Clients by type', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:client', viz: 'donut', groupBy: { field: 'client_type', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c2', title: 'New clients over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:client', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent clients', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:client', titleField: 'business_name', subtitleField: 'client_type', limit: 6 } },
          ],
        },
      },
    },

    // ── 2. Job ────────────────────────────────────────────────────────────
    {
      packFormId: 'job',
      title: 'Job',
      icon: 'Briefcase',
      description:
        'Track a piece of work through its lifecycle, from lead to completion, linked to a client.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'client',
          type: 'linked_record',
          label: 'Client',
          required: true,
          properties: { targetFormId: '@pack:client' },
        },
        {
          id: 'title',
          type: 'short_text',
          label: 'Job Title',
          required: true,
          properties: { placeholder: 'e.g. Kitchen renovation' },
        },
        {
          id: 'service_type',
          type: 'dropdown',
          label: 'Service Type',
          required: true,
          properties: {
            options: [
              { id: 'consulting', label: 'Consulting', value: 'consulting' },
              { id: 'installation', label: 'Installation', value: 'installation' },
              { id: 'repair', label: 'Repair / Maintenance', value: 'repair' },
              { id: 'design', label: 'Design', value: 'design' },
              { id: 'support', label: 'Support', value: 'support' },
              { id: 'other-service', label: 'Other', value: 'other-service' },
            ],
          },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'lead', label: 'Lead', value: 'lead' },
              { id: 'quoted', label: 'Quoted', value: 'quoted' },
              { id: 'won', label: 'Won', value: 'won' },
              { id: 'in-progress', label: 'In Progress', value: 'in-progress' },
              { id: 'completed', label: 'Completed', value: 'completed' },
              { id: 'closed', label: 'Closed', value: 'closed' },
            ],
          },
        },
        {
          id: 'start_date',
          type: 'date',
          label: 'Start Date',
          required: false,
          properties: {},
        },
        {
          id: 'description',
          type: 'long_text',
          label: 'Description',
          required: false,
          properties: { placeholder: 'Scope of work, deliverables, and any special requirements' },
        },
        {
          id: 'estimated_value',
          type: 'number',
          label: 'Estimated Value ($)',
          required: false,
          properties: { placeholder: '0.00', min: 0 },
        },
      ],
      customScreen: {
        enabled: true,
        allowNewResponses: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Total jobs', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:job', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Pipeline value', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:job', viz: 'kpi', measure: { fn: 'sum', field: 'estimated_value' } } },
            { id: 'k3', title: 'Avg job value', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:job', viz: 'kpi', measure: { fn: 'avg', field: 'estimated_value' } } },
            { id: 'c1', title: 'Jobs by stage', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:job', viz: 'bar', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Jobs by service type', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:job', viz: 'donut', groupBy: { field: 'service_type', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'l1', title: 'Recent jobs', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:job', titleField: 'title', subtitleField: 'status', limit: 6 } },
          ],
        },
      },
    },

    // ── 3. Quote ──────────────────────────────────────────────────────────
    {
      packFormId: 'quote',
      title: 'Quote',
      icon: 'FileText',
      description: 'Issue a priced quote against a job with subtotal, tax, total, and validity.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'job',
          type: 'linked_record',
          label: 'Job',
          required: true,
          properties: { targetFormId: '@pack:job' },
        },
        {
          id: 'quote_number',
          type: 'short_text',
          label: 'Quote Number',
          required: true,
          properties: { placeholder: 'e.g. Q-1001' },
        },
        {
          id: 'issue_date',
          type: 'date',
          label: 'Issue Date',
          required: true,
          properties: {},
        },
        {
          id: 'valid_until',
          type: 'date',
          label: 'Valid Until',
          required: false,
          properties: {},
        },
        {
          id: 'subtotal',
          type: 'number',
          label: 'Subtotal ($)',
          required: true,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'tax',
          type: 'number',
          label: 'Tax ($)',
          required: false,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'total',
          type: 'number',
          label: 'Total ($)',
          required: true,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'draft', label: 'Draft', value: 'draft' },
              { id: 'sent', label: 'Sent', value: 'sent' },
              { id: 'accepted', label: 'Accepted', value: 'accepted' },
              { id: 'declined', label: 'Declined', value: 'declined' },
              { id: 'expired', label: 'Expired', value: 'expired' },
            ],
          },
        },
      ],
      customScreen: {
        enabled: true,
        allowNewResponses: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Total quotes', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:quote', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Quoted value', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:quote', viz: 'kpi', measure: { fn: 'sum', field: 'total' } } },
            { id: 'k3', title: 'Avg quote', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:quote', viz: 'kpi', measure: { fn: 'avg', field: 'total' } } },
            { id: 'c1', title: 'Quotes by status', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:quote', viz: 'bar', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c2', title: 'Quoted value over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:quote', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'sum', field: 'total' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent quotes', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:quote', titleField: 'quote_number', subtitleField: 'status', limit: 6 } },
          ],
        },
      },
    },

    // ── 4. Invoice ────────────────────────────────────────────────────────
    {
      packFormId: 'invoice',
      title: 'Invoice',
      icon: 'Receipt',
      description:
        'Bill a client for a completed job and track how much has been paid and what remains.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'job',
          type: 'linked_record',
          label: 'Job',
          required: true,
          properties: { targetFormId: '@pack:job' },
        },
        {
          id: 'client',
          type: 'linked_record',
          label: 'Client',
          required: true,
          properties: { targetFormId: '@pack:client' },
        },
        {
          id: 'invoice_number',
          type: 'short_text',
          label: 'Invoice Number',
          required: true,
          properties: { placeholder: 'e.g. INV-2001' },
        },
        {
          id: 'issue_date',
          type: 'date',
          label: 'Issue Date',
          required: true,
          properties: {},
        },
        {
          id: 'due_date',
          type: 'date',
          label: 'Due Date',
          required: true,
          properties: {},
        },
        {
          id: 'amount',
          type: 'number',
          label: 'Amount ($)',
          required: true,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'amount_paid',
          type: 'number',
          label: 'Amount Paid ($)',
          required: false,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'draft', label: 'Draft', value: 'draft' },
              { id: 'sent', label: 'Sent', value: 'sent' },
              { id: 'part-paid', label: 'Part Paid', value: 'part-paid' },
              { id: 'paid', label: 'Paid', value: 'paid' },
              { id: 'overdue', label: 'Overdue', value: 'overdue' },
            ],
          },
        },
      ],
      customScreen: {
        enabled: true,
        allowNewResponses: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Total invoices', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Total invoiced', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }] } },
            { id: 'k3', title: 'Total collected', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'sum', field: 'amount_paid' } } },
            { id: 'c1', title: 'Invoices by status', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'bar', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c2', title: 'Invoiced over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }], seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent invoices', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:invoice', titleField: 'invoice_number', subtitleField: 'status', limit: 6 } },
          ],
        },
      },
    },

    // ── 5. Payment ────────────────────────────────────────────────────────
    {
      packFormId: 'payment',
      title: 'Payment',
      icon: 'CreditCard',
      description: 'Record a payment received against an invoice, including method and reference.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'invoice',
          type: 'linked_record',
          label: 'Invoice',
          required: true,
          properties: { targetFormId: '@pack:invoice' },
        },
        {
          id: 'payment_date',
          type: 'date',
          label: 'Payment Date',
          required: true,
          properties: {},
        },
        {
          id: 'amount',
          type: 'number',
          label: 'Amount ($)',
          required: true,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'method',
          type: 'dropdown',
          label: 'Payment Method',
          required: true,
          properties: {
            options: [
              { id: 'card', label: 'Card', value: 'card' },
              { id: 'bank-transfer', label: 'Bank Transfer', value: 'bank-transfer' },
              { id: 'cash', label: 'Cash', value: 'cash' },
              { id: 'cheque', label: 'Cheque', value: 'cheque' },
              { id: 'other-method', label: 'Other', value: 'other-method' },
            ],
          },
        },
        {
          id: 'reference',
          type: 'short_text',
          label: 'Reference',
          required: false,
          properties: { placeholder: 'Transaction ID or memo' },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Any details about this payment' },
        },
      ],
      customScreen: {
        enabled: true,
        allowNewResponses: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Total payments', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Total collected', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'sum', field: 'amount' } } },
            { id: 'k3', title: 'Avg payment', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'avg', field: 'amount' } } },
            { id: 'c1', title: 'Payments by method', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'donut', groupBy: { field: 'method', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c2', title: 'Payments over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'sum', field: 'amount' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent payments', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:payment', titleField: 'reference', subtitleField: 'method', limit: 6 } },
          ],
        },
      },
    },
  ],

  // ────────────────────────────────────────────────────────────────────────
  // APPS
  // ────────────────────────────────────────────────────────────────────────
  apps: [
    {
      packAppId: 'billing-pipeline',
      name: 'Billing Pipeline',
      description:
        'A universal job-to-cash workspace for any service business: manage clients, jobs, quotes, invoices, and payments with a live billing dashboard.',
      settings: { icon: 'Receipt' },
      theme: {
        primaryColor: '#7c3aed',
        backgroundColor: '#0f172a',
        textColor: '#f8fafc',
        fontFamily: 'Inter',
        borderRadius: 'medium',
      },
      forms: [
        { packFormId: 'client', displayName: 'Clients', sortOrder: 1, isVisible: true },
        { packFormId: 'job', displayName: 'Jobs', sortOrder: 2, isVisible: true },
        { packFormId: 'quote', displayName: 'Quotes', sortOrder: 3, isVisible: true },
        { packFormId: 'invoice', displayName: 'Invoices', sortOrder: 4, isVisible: true },
        { packFormId: 'payment', displayName: 'Payments', sortOrder: 5, isVisible: true },
      ],
      roles: [
        {
          name: 'Business Owner',
          description: 'Full access to clients, jobs, quotes, invoices, and payments.',
          permissions: [
            { packFormId: 'client', permission: 'submit_responses' },
            { packFormId: 'client', permission: 'view_all_responses' },
            { packFormId: 'client', permission: 'edit_responses' },
            { packFormId: 'client', permission: 'delete_responses' },
            { packFormId: 'client', permission: 'export_responses' },
            { packFormId: 'job', permission: 'submit_responses' },
            { packFormId: 'job', permission: 'view_all_responses' },
            { packFormId: 'job', permission: 'edit_responses' },
            { packFormId: 'job', permission: 'delete_responses' },
            { packFormId: 'job', permission: 'export_responses' },
            { packFormId: 'quote', permission: 'submit_responses' },
            { packFormId: 'quote', permission: 'view_all_responses' },
            { packFormId: 'quote', permission: 'edit_responses' },
            { packFormId: 'quote', permission: 'delete_responses' },
            { packFormId: 'quote', permission: 'export_responses' },
            { packFormId: 'invoice', permission: 'submit_responses' },
            { packFormId: 'invoice', permission: 'view_all_responses' },
            { packFormId: 'invoice', permission: 'edit_responses' },
            { packFormId: 'invoice', permission: 'delete_responses' },
            { packFormId: 'invoice', permission: 'export_responses' },
            { packFormId: 'payment', permission: 'submit_responses' },
            { packFormId: 'payment', permission: 'view_all_responses' },
            { packFormId: 'payment', permission: 'edit_responses' },
            { packFormId: 'payment', permission: 'delete_responses' },
            { packFormId: 'payment', permission: 'export_responses' },
          ],
        },
      ],
      reports: [
        {
          reportId: 'pipeline-by-stage',
          kind: 'chart',
          name: 'Pipeline by stage',
          description: 'Estimated value of jobs grouped by pipeline stage.',
          spec: {
            formId: '@pack:job',
            viz: 'bar',
            groupBy: { field: 'status' },
            measure: { fn: 'sum', field: 'estimated_value' },
            seriesSort: 'value',
            sort: 'desc',
          },
        },
        {
          reportId: 'invoiced-by-client',
          kind: 'chart',
          name: 'Invoiced by client',
          description: 'Total invoiced to each client, leaving out drafts.',
          spec: {
            formId: '@pack:invoice',
            viz: 'bar',
            joins: [{ via: 'client', formId: '@pack:client', type: 'left' }],
            groupBy: { field: '@pack:client::business_name' },
            measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }],
            seriesSort: 'value',
            sort: 'desc',
            limit: 10,
          },
        },
        {
          reportId: 'revenue-over-time',
          kind: 'chart',
          name: 'Revenue over time',
          description: 'Amount invoiced by month, leaving out drafts.',
          spec: {
            formId: '@pack:invoice',
            viz: 'line',
            groupBy: { field: '__submitted_at', bucket: 'month' },
            measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }],
          },
        },
        {
          reportId: 'total-invoiced',
          kind: 'chart',
          name: 'Total invoiced',
          description: 'Total of all invoices, leaving out drafts.',
          spec: {
            formId: '@pack:invoice',
            viz: 'kpi',
            measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }],
          },
        },
        {
          reportId: 'billing-pipeline-overview',
          kind: 'document',
          name: 'Billing Pipeline overview',
          description: 'Combined overview of pipeline health and billing performance.',
          blocks: [
            {
              kind: 'text',
              title: 'Billing Pipeline Overview',
              body: 'This report summarises the health of the job-to-cash pipeline. It shows where jobs sit by estimated value across each pipeline stage, how invoiced revenue is distributed across clients, how revenue has trended month-by-month, and the total amount invoiced to date.',
            },
            { kind: 'report', reportId: 'pipeline-by-stage', caption: 'Jobs by stage (estimated value)' },
            { kind: 'report', reportId: 'invoiced-by-client', caption: 'Invoice totals per client' },
            { kind: 'report', reportId: 'revenue-over-time', caption: 'Monthly invoiced revenue' },
            { kind: 'report', reportId: 'total-invoiced', caption: 'Total invoiced (all time)' },
          ],
        },
      ],
      customScreen: {
        enabled: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Clients', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:client', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Jobs', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:job', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k3', title: 'Total invoiced', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }] } },
            { id: 'k4', title: 'Collected', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'sum', field: 'amount' } } },
            { id: 'c1', title: 'Revenue over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'line', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'ne', value: 'draft' }], seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Pipeline by stage', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:job', viz: 'bar', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'sum', field: 'estimated_value' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent invoices', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:invoice', titleField: 'invoice_number', subtitleField: 'status', limit: 6 } },
            { id: 'a2', title: 'Recent activity', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'activity' },
            { id: 'a1', title: 'Quick actions', layout: { x: 0, y: 7, w: 12, h: 1 }, kind: 'actions' },
          ],
        },
      },
    },
  ],
};

export default jobInvoicePack;

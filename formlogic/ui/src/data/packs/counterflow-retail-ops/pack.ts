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
  primaryColor: '#9333ea',
  backgroundColor: '#ffffff',
  textColor: '#1f2937',
  fontFamily: 'Inter',
  borderRadius: 'medium',
};

// ── Pack data ───────────────────────────────────────────────────────────────

export const counterFlowPack: PackData = {
  formatVersion: 1,
  packMeta: {
    id: 'counterflow-retail-ops',
    name: 'CounterFlow — Retail Store Operations',
    description:
      'The operational side of a boutique, gift shop or pop-up around the POS: track products and stock levels, log every movement, run store tasks, manage the team and suppliers, and resolve returns — all linked together.',
    version: '1.0.1',
    author: 'FormLogic',
    tags: ['retail', 'stock', 'store-ops', 'suppliers', 'tasks'],
  },

  // ────────────────────────────────────────────────────────────────────────
  // FORMS
  // ────────────────────────────────────────────────────────────────────────
  forms: [
    // ── 1. Supplier ───────────────────────────────────────────────────────
    {
      packFormId: 'supplier',
      title: 'Supplier',
      icon: 'Truck',
      description:
        'Keep a supplier on file with contact details, lead time and payment terms.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Supplier',
          description: 'Add a supplier with contact details, lead time and payment terms so reordering is one call, not a hunt.',
          required: false,
          properties: {},
        },
        {
          id: 'supplier_name',
          type: 'short_text',
          label: 'Supplier Name',
          required: true,
          properties: { placeholder: 'e.g. Harbour Lane Wholesale' },
        },
        {
          id: 'contact_person',
          type: 'short_text',
          label: 'Contact Person',
          required: false,
          properties: { placeholder: 'Who you talk to when ordering' },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email',
          required: false,
          properties: { placeholder: 'orders@supplier.com' },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'website',
          type: 'url',
          label: 'Website',
          required: false,
          properties: { placeholder: 'https://supplier.com' },
        },
        {
          id: 'lead_time_days',
          type: 'number',
          label: 'Lead Time (days)',
          required: false,
          properties: { placeholder: '7', min: 0, step: 1 },
        },
        {
          id: 'payment_terms',
          type: 'dropdown',
          label: 'Payment Terms',
          required: false,
          properties: {
            options: [
              { id: 'prepaid', label: 'Prepaid', value: 'prepaid' },
              { id: 'cod', label: 'COD', value: 'cod' },
              { id: 'net-7', label: 'Net 7', value: 'net-7' },
              { id: 'net-30', label: 'Net 30', value: 'net-30' },
              { id: 'net-60', label: 'Net 60', value: 'net-60' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Minimum order, freight notes, seasonal cut-offs…' },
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
            { id: 'k1', title: 'Total suppliers', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:supplier', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Avg lead time (days)', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:supplier', viz: 'kpi', measure: { fn: 'avg', field: 'lead_time_days' } } },
            { id: 'c1', title: 'By payment terms', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:supplier', viz: 'donut', groupBy: { field: 'payment_terms', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c2', title: 'Avg lead time by terms', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:supplier', viz: 'bar', groupBy: { field: 'payment_terms', bucket: 'none' }, measure: { fn: 'avg', field: 'lead_time_days' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent suppliers', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:supplier', titleField: 'supplier_name', subtitleField: 'contact_person', limit: 8 } },
          ],
        },
      },
    },

    // ── 2. Product ────────────────────────────────────────────────────────
    {
      packFormId: 'product',
      title: 'Product',
      icon: 'Package',
      description:
        'Add a product to the catalogue with SKU, pricing, stock level and reorder point.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Product',
          description: 'Put a product on the wall with pricing, stock on hand and the reorder point that keeps the shelf full.',
          required: false,
          properties: {},
        },
        {
          id: 'sku',
          type: 'short_text',
          label: 'SKU',
          required: true,
          properties: { placeholder: 'e.g. APP-0041' },
        },
        {
          id: 'product_name',
          type: 'short_text',
          label: 'Product Name',
          required: true,
          properties: { placeholder: 'e.g. Linen Throw (Sage)' },
        },
        {
          id: 'category',
          type: 'dropdown',
          label: 'Category',
          required: false,
          properties: {
            options: [
              { id: 'apparel', label: 'Apparel', value: 'apparel' },
              { id: 'homewares', label: 'Homewares', value: 'homewares' },
              { id: 'gifts', label: 'Gifts', value: 'gifts' },
              { id: 'stationery', label: 'Stationery', value: 'stationery' },
              { id: 'jewellery', label: 'Jewellery', value: 'jewellery' },
              { id: 'seasonal', label: 'Seasonal', value: 'seasonal' },
            ],
          },
        },
        {
          id: 'supplier',
          type: 'linked_record',
          label: 'Supplier',
          required: true,
          properties: { targetFormId: '@pack:supplier' },
        },
        {
          id: 'cost_price',
          type: 'number',
          label: 'Cost Price ($)',
          required: false,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'retail_price',
          type: 'number',
          label: 'Retail Price ($)',
          required: false,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'current_stock',
          type: 'number',
          label: 'Current Stock',
          required: false,
          properties: { placeholder: '0', min: 0, step: 1 },
        },
        {
          id: 'reorder_point',
          type: 'number',
          label: 'Reorder Point',
          required: false,
          properties: { placeholder: '5', min: 0, step: 1 },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'active', label: 'Active', value: 'active' },
              { id: 'low-stock', label: 'Low stock', value: 'low-stock' },
              { id: 'discontinued', label: 'Discontinued', value: 'discontinued' },
            ],
          },
        },
        {
          id: 'photo',
          type: 'file_upload',
          label: 'Product Photo',
          required: false,
          properties: {
            acceptedFileTypes: ['.jpg', '.png', '.webp'],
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
            { id: 'k1', title: 'Total products', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:product', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Units on hand', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:product', viz: 'kpi', measure: { fn: 'sum', field: 'current_stock' } } },
            { id: 'c2', title: 'By status', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:product', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c1', title: 'By category', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:product', viz: 'bar', groupBy: { field: 'category', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c3', title: 'New products over time', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:product', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent products', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:product', titleField: 'product_name', subtitleField: 'sku', limit: 8 } },
          ],
        },
      },
    },
    // ── 3. Stock Movement ─────────────────────────────────────────────────
    {
      packFormId: 'stock-movement',
      title: 'Stock Movement',
      icon: 'Boxes',
      description:
        'Record a stock change, linking the product, the movement type and the quantity in or out.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Stock Movement',
          description: 'Log stock in or out, from deliveries to damage, so the numbers on the shelf stay true.',
          required: false,
          properties: {},
        },
        {
          id: 'product',
          type: 'linked_record',
          label: 'Product',
          required: true,
          properties: { targetFormId: '@pack:product' },
        },
        {
          id: 'movement_type',
          type: 'dropdown',
          label: 'Movement Type',
          required: true,
          properties: {
            options: [
              { id: 'sale-adjustment', label: 'Sale adjustment', value: 'sale-adjustment' },
              { id: 'delivery', label: 'Delivery', value: 'delivery' },
              { id: 'return', label: 'Return', value: 'return' },
              { id: 'damage', label: 'Damage', value: 'damage' },
              { id: 'stock-count', label: 'Stock count', value: 'stock-count' },
            ],
          },
        },
        {
          id: 'quantity_change',
          type: 'number',
          label: 'Quantity Change',
          description: 'Positive for stock in, negative for stock out.',
          required: true,
          properties: { placeholder: 'e.g. 12 in, -3 out', step: 1 },
        },
        {
          id: 'reason',
          type: 'long_text',
          label: 'Reason',
          required: false,
          properties: { placeholder: 'Why the stock level changed…' },
        },
        {
          id: 'date',
          type: 'date',
          label: 'Date',
          required: true,
          properties: {},
        },
        {
          id: 'staff_member',
          type: 'linked_record',
          label: 'Staff Member',
          required: true,
          properties: { targetFormId: '@pack:staff' },
        },
        {
          id: 'reference',
          type: 'short_text',
          label: 'Reference',
          required: false,
          properties: { placeholder: 'Delivery docket or count sheet number' },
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
            { id: 'k1', title: 'Total movements', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Net units moved', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'kpi', measure: { fn: 'sum', field: 'quantity_change' } } },
            { id: 'c1', title: 'By movement type', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'bar', groupBy: { field: 'movement_type', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c2', title: 'Movements over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c3', title: 'Top products moved', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'bar', joins: [{ via: 'product', formId: '@pack:product', type: 'left' }], groupBy: { field: '@pack:product::product_name', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent movements', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:stock-movement', subtitleField: 'reference', limit: 8 } },
          ],
        },
      },
    },

    // ── 4. Store Task ─────────────────────────────────────────────────────
    {
      packFormId: 'store-task',
      title: 'Store Task',
      icon: 'ListChecks',
      description:
        'Raise a store task with an area, priority, owner and due date.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Store Task',
          description: 'Raise a job for the floor, the stockroom or the displays and give it an owner and a due date.',
          required: false,
          properties: {},
        },
        {
          id: 'task_title',
          type: 'short_text',
          label: 'Task Title',
          required: true,
          properties: { placeholder: 'e.g. Rebuild the window display' },
        },
        {
          id: 'area',
          type: 'dropdown',
          label: 'Area',
          required: false,
          properties: {
            options: [
              { id: 'floor', label: 'Floor', value: 'floor' },
              { id: 'stockroom', label: 'Stockroom', value: 'stockroom' },
              { id: 'display', label: 'Display', value: 'display' },
              { id: 'admin', label: 'Admin', value: 'admin' },
              { id: 'online', label: 'Online', value: 'online' },
            ],
          },
        },
        {
          id: 'priority',
          type: 'dropdown',
          label: 'Priority',
          required: true,
          properties: {
            options: [
              { id: 'low', label: 'Low', value: 'low' },
              { id: 'medium', label: 'Medium', value: 'medium' },
              { id: 'high', label: 'High', value: 'high' },
            ],
          },
        },
        {
          id: 'assigned_to',
          type: 'linked_record',
          label: 'Assigned To',
          required: true,
          properties: { targetFormId: '@pack:staff' },
        },
        {
          id: 'due_date',
          type: 'date',
          label: 'Due Date',
          required: false,
          properties: {},
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'to-do', label: 'To do', value: 'to-do' },
              { id: 'doing', label: 'Doing', value: 'doing' },
              { id: 'done', label: 'Done', value: 'done' },
              { id: 'blocked', label: 'Blocked', value: 'blocked' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Anything the person picking this up should know…' },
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
            { id: 'k1', title: 'Total tasks', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:store-task', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Open tasks', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:store-task', viz: 'kpi', filters: [{ field: 'status', op: 'ne', value: 'done' }], measure: { fn: 'count' } } },
            { id: 'c1', title: 'By status', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:store-task', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c2', title: 'By area', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:store-task', viz: 'bar', groupBy: { field: 'area', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c3', title: 'By priority', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:store-task', viz: 'bar', groupBy: { field: 'priority', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 3 } },
            { id: 'l1', title: 'Recent tasks', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:store-task', titleField: 'task_title', limit: 8 } },
          ],
        },
      },
    },

    // ── 5. Staff Member ───────────────────────────────────────────────────
    {
      packFormId: 'staff',
      title: 'Staff Member',
      icon: 'Users',
      description:
        'Add a staff member to the roster with their role, contact details and usual days.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Staff Member',
          description: 'Add a team member with their role and usual days so rostering and task handoffs are easy.',
          required: false,
          properties: {},
        },
        {
          id: 'name',
          type: 'short_text',
          label: 'Name',
          required: true,
          properties: { placeholder: 'Full name' },
        },
        {
          id: 'role',
          type: 'dropdown',
          label: 'Role',
          required: true,
          properties: {
            options: [
              { id: 'store-manager', label: 'Store manager', value: 'store-manager' },
              { id: 'sales-assistant', label: 'Sales assistant', value: 'sales-assistant' },
              { id: 'visual-merchandiser', label: 'Visual merchandiser', value: 'visual-merchandiser' },
              { id: 'online-orders', label: 'Online orders', value: 'online-orders' },
            ],
          },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email',
          required: false,
          properties: { placeholder: 'name@example.com' },
        },
        {
          id: 'usual_days',
          type: 'checkboxes',
          label: 'Usual Days',
          required: false,
          properties: {
            options: [
              { id: 'monday', label: 'Monday', value: 'monday' },
              { id: 'tuesday', label: 'Tuesday', value: 'tuesday' },
              { id: 'wednesday', label: 'Wednesday', value: 'wednesday' },
              { id: 'thursday', label: 'Thursday', value: 'thursday' },
              { id: 'friday', label: 'Friday', value: 'friday' },
              { id: 'saturday', label: 'Saturday', value: 'saturday' },
              { id: 'sunday', label: 'Sunday', value: 'sunday' },
            ],
          },
        },
        {
          id: 'active',
          type: 'dropdown',
          label: 'Active',
          required: true,
          properties: {
            options: [
              { id: 'active', label: 'Active', value: 'active' },
              { id: 'inactive', label: 'Inactive', value: 'inactive' },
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
            { id: 'k1', title: 'Total staff', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:staff', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Active staff', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:staff', viz: 'kpi', filters: [{ field: 'active', op: 'eq', value: 'active' }], measure: { fn: 'count' } } },
            { id: 'c2', title: 'Active vs inactive', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:staff', viz: 'donut', groupBy: { field: 'active', bucket: 'none' }, measure: { fn: 'count' }, limit: 4 } },
            { id: 'c1', title: 'By role', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:staff', viz: 'bar', groupBy: { field: 'role', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c3', title: 'Coverage by day', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:staff', viz: 'bar', groupBy: { field: 'usual_days', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 7 } },
            { id: 'l1', title: 'Roster', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:staff', titleField: 'name', subtitleField: 'role', limit: 8 } },
          ],
        },
      },
    },

    // ── 6. Return & Issue ─────────────────────────────────────────────────
    {
      packFormId: 'return-issue',
      title: 'Return & Issue',
      icon: 'RotateCcw',
      description:
        'Log a customer return, exchange, fault or complaint with its amount and status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Return or Issue',
          description: 'Log a return, exchange or fault while the customer is still at the counter.',
          required: false,
          properties: {},
        },
        {
          id: 'product',
          type: 'linked_record',
          label: 'Product',
          required: true,
          properties: { targetFormId: '@pack:product' },
        },
        {
          id: 'customer_name',
          type: 'short_text',
          label: 'Customer Name',
          required: false,
          properties: { placeholder: 'Who brought it back' },
        },
        {
          id: 'issue_type',
          type: 'dropdown',
          label: 'Issue Type',
          required: true,
          properties: {
            options: [
              { id: 'return', label: 'Return', value: 'return' },
              { id: 'exchange', label: 'Exchange', value: 'exchange' },
              { id: 'fault', label: 'Fault', value: 'fault' },
              { id: 'complaint', label: 'Complaint', value: 'complaint' },
            ],
          },
        },
        {
          id: 'date',
          type: 'date',
          label: 'Date',
          required: true,
          properties: {},
        },
        {
          id: 'amount',
          type: 'number',
          label: 'Amount ($)',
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
              { id: 'open', label: 'Open', value: 'open' },
              { id: 'processing', label: 'Processing', value: 'processing' },
              { id: 'resolved', label: 'Resolved', value: 'resolved' },
              { id: 'declined', label: 'Declined', value: 'declined' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'What happened and what was agreed…' },
        },
        {
          id: 'photo',
          type: 'file_upload',
          label: 'Photo',
          required: false,
          properties: {
            acceptedFileTypes: ['.jpg', '.png'],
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
            { id: 'k1', title: 'Total cases', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:return-issue', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Total value', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:return-issue', viz: 'kpi', measure: { fn: 'sum', field: 'amount' } } },
            { id: 'c2', title: 'By status', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:return-issue', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c1', title: 'By issue type', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:return-issue', viz: 'bar', groupBy: { field: 'issue_type', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 6 } },
            { id: 'c3', title: 'Cases over time', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:return-issue', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent cases', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:return-issue', titleField: 'customer_name', subtitleField: 'issue_type', limit: 8 } },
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
      packAppId: 'counterflow',
      name: 'CounterFlow',
      description:
        'A retail operations hub for the counter: watch stock levels and value, log movements, run store tasks, keep the team and suppliers organised, and clear the returns queue from one dashboard.',
      settings: { icon: 'Store' },
      theme: {
        primaryColor: '#9333ea',
        backgroundColor: '#0f172a',
        textColor: '#f8fafc',
        fontFamily: 'Inter',
        borderRadius: 'medium',
      },
      forms: [
        { packFormId: 'supplier', displayName: 'Suppliers', sortOrder: 1, isVisible: true },
        { packFormId: 'product', displayName: 'Products', sortOrder: 2, isVisible: true },
        { packFormId: 'stock-movement', displayName: 'Stock Movements', sortOrder: 3, isVisible: true },
        { packFormId: 'store-task', displayName: 'Store Tasks', sortOrder: 4, isVisible: true },
        { packFormId: 'staff', displayName: 'Staff', sortOrder: 5, isVisible: true },
        { packFormId: 'return-issue', displayName: 'Returns & Issues', sortOrder: 6, isVisible: true },
      ],
      customScreen: {
        enabled: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Products', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:product', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Stock movements', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k3', title: 'Open tasks', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:store-task', viz: 'kpi', filters: [{ field: 'status', op: 'ne', value: 'done' }], measure: { fn: 'count' } } },
            { id: 'k4', title: 'Open returns', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:return-issue', viz: 'kpi', filters: [{ field: 'status', op: 'eq', value: 'open' }], measure: { fn: 'count' } } },
            { id: 'c1', title: 'Stock movements over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:stock-movement', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Products by category', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:product', viz: 'bar', groupBy: { field: 'category', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent movements', layout: { x: 0, y: 4, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:stock-movement', subtitleField: 'reference', limit: 6 } },
            { id: 'act1', title: 'Activity', layout: { x: 8, y: 4, w: 4, h: 3 }, kind: 'activity' },
            { id: 'a1', title: 'Quick actions', layout: { x: 0, y: 7, w: 12, h: 1 }, kind: 'actions' },
          ],
        },
      },
      roles: [
        {
          name: 'Store Owner',
          description: 'Full access to every CounterFlow form.',
          permissions: [
            { packFormId: 'supplier', permission: 'submit_responses' },
            { packFormId: 'supplier', permission: 'view_all_responses' },
            { packFormId: 'supplier', permission: 'edit_responses' },
            { packFormId: 'supplier', permission: 'delete_responses' },
            { packFormId: 'supplier', permission: 'export_responses' },
            { packFormId: 'product', permission: 'submit_responses' },
            { packFormId: 'product', permission: 'view_all_responses' },
            { packFormId: 'product', permission: 'edit_responses' },
            { packFormId: 'product', permission: 'delete_responses' },
            { packFormId: 'product', permission: 'export_responses' },
            { packFormId: 'stock-movement', permission: 'submit_responses' },
            { packFormId: 'stock-movement', permission: 'view_all_responses' },
            { packFormId: 'stock-movement', permission: 'edit_responses' },
            { packFormId: 'stock-movement', permission: 'delete_responses' },
            { packFormId: 'stock-movement', permission: 'export_responses' },
            { packFormId: 'store-task', permission: 'submit_responses' },
            { packFormId: 'store-task', permission: 'view_all_responses' },
            { packFormId: 'store-task', permission: 'edit_responses' },
            { packFormId: 'store-task', permission: 'delete_responses' },
            { packFormId: 'store-task', permission: 'export_responses' },
            { packFormId: 'staff', permission: 'submit_responses' },
            { packFormId: 'staff', permission: 'view_all_responses' },
            { packFormId: 'staff', permission: 'edit_responses' },
            { packFormId: 'staff', permission: 'delete_responses' },
            { packFormId: 'staff', permission: 'export_responses' },
            { packFormId: 'return-issue', permission: 'submit_responses' },
            { packFormId: 'return-issue', permission: 'view_all_responses' },
            { packFormId: 'return-issue', permission: 'edit_responses' },
            { packFormId: 'return-issue', permission: 'delete_responses' },
            { packFormId: 'return-issue', permission: 'export_responses' },
          ],
        },
        {
          name: 'Store Manager',
          description: 'Runs the floor day to day: stock, tasks and returns, with the supplier book on hand.',
          permissions: [
            { packFormId: 'supplier', permission: 'submit_responses' },
            { packFormId: 'supplier', permission: 'view_all_responses' },
            { packFormId: 'supplier', permission: 'edit_responses' },
            { packFormId: 'product', permission: 'submit_responses' },
            { packFormId: 'product', permission: 'view_all_responses' },
            { packFormId: 'product', permission: 'edit_responses' },
            { packFormId: 'stock-movement', permission: 'submit_responses' },
            { packFormId: 'stock-movement', permission: 'view_all_responses' },
            { packFormId: 'stock-movement', permission: 'edit_responses' },
            { packFormId: 'store-task', permission: 'submit_responses' },
            { packFormId: 'store-task', permission: 'view_all_responses' },
            { packFormId: 'store-task', permission: 'edit_responses' },
            { packFormId: 'store-task', permission: 'delete_responses' },
            { packFormId: 'staff', permission: 'view_all_responses' },
            { packFormId: 'return-issue', permission: 'submit_responses' },
            { packFormId: 'return-issue', permission: 'view_all_responses' },
            { packFormId: 'return-issue', permission: 'edit_responses' },
          ],
        },
        {
          name: 'Sales Assistant',
          description: 'Works the counter: logs movements and returns, and picks up store tasks.',
          permissions: [
            { packFormId: 'supplier', permission: 'view_all_responses' },
            { packFormId: 'staff', permission: 'view_all_responses' },
            { packFormId: 'product', permission: 'view_all_responses' },
            { packFormId: 'stock-movement', permission: 'submit_responses' },
            { packFormId: 'stock-movement', permission: 'view_all_responses' },
            { packFormId: 'store-task', permission: 'submit_responses' },
            { packFormId: 'store-task', permission: 'view_all_responses' },
            { packFormId: 'store-task', permission: 'edit_responses' },
            { packFormId: 'return-issue', permission: 'submit_responses' },
            { packFormId: 'return-issue', permission: 'view_all_responses' },
          ],
        },
      ],
      reports: [
        {
          reportId: 'units-on-hand',
          kind: 'chart' as const,
          name: 'Units on hand',
          description: 'Total units currently in stock, summed across every product in the catalogue.',
          spec: {
            formId: '@pack:product',
            viz: 'kpi' as const,
            measure: { fn: 'sum' as const, field: 'current_stock' },
          },
        },
        {
          reportId: 'products-by-category',
          kind: 'chart' as const,
          name: 'Products by category',
          description: 'Count of catalogue products broken down by category.',
          spec: {
            formId: '@pack:product',
            viz: 'bar' as const,
            groupBy: { field: 'category' },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'movements-by-product',
          kind: 'chart' as const,
          name: 'Movements by product',
          description: 'Which products move most, counted from the stock ledger via the linked product.',
          spec: {
            formId: '@pack:stock-movement',
            viz: 'bar' as const,
            joins: [{ via: 'product', formId: '@pack:product', type: 'left' as const }],
            groupBy: { field: '@pack:product::product_name' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'movements-over-time',
          kind: 'chart' as const,
          name: 'Stock movements over time',
          description: 'Monthly trend of stock movements logged.',
          spec: {
            formId: '@pack:stock-movement',
            viz: 'line' as const,
            groupBy: { field: '__submitted_at', bucket: 'month' as const },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'returns-by-issue-type',
          kind: 'chart' as const,
          name: 'Returns by issue type',
          description: 'Count of customer returns and issues broken down by type.',
          spec: {
            formId: '@pack:return-issue',
            viz: 'bar' as const,
            groupBy: { field: 'issue_type' },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'open-store-tasks',
          kind: 'chart' as const,
          name: 'Open store tasks',
          description: 'Count of store tasks not yet done.',
          spec: {
            formId: '@pack:store-task',
            viz: 'kpi' as const,
            filters: [{ field: 'status', op: 'ne', value: 'done' }],
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'counterflow-overview',
          kind: 'document' as const,
          name: 'Store operations overview',
          description: 'High-level summary of stock, movements, tasks and returns across the store.',
          blocks: [
            {
              kind: 'text' as const,
              title: 'Store operations overview',
              body: 'This report summarises the operational state of the store: what is on the shelf, how stock is moving, the task load on the team, and the returns picture. Use it for the weekly walk-through with staff, or as a snapshot before reorder day.',
            },
            { kind: 'report' as const, reportId: 'units-on-hand', caption: 'Total units in stock across the catalogue.' },
            { kind: 'report' as const, reportId: 'products-by-category', caption: 'How the range splits by category.' },
            { kind: 'report' as const, reportId: 'movements-over-time', caption: 'Month-by-month stock movement volume.' },
            { kind: 'report' as const, reportId: 'movements-by-product', caption: 'The products that move most often.' },
            { kind: 'report' as const, reportId: 'returns-by-issue-type', caption: 'Returns and issues by type.' },
            { kind: 'report' as const, reportId: 'open-store-tasks', caption: 'Store tasks still open.' },
          ],
        },
      ],
    },
  ],
};

export default counterFlowPack;

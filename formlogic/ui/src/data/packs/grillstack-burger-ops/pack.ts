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
  primaryColor: '#ea580c',
  backgroundColor: '#ffffff',
  textColor: '#1f2937',
  fontFamily: 'Inter',
  borderRadius: 'medium',
};

// ── Pack data ───────────────────────────────────────────────────────────────

export const grillStackPack: PackData = {
  formatVersion: 1,
  packMeta: {
    id: 'grillstack-burger-ops',
    name: 'GrillStack — Burger Shop Command Center',
    description:
      'A burger shop command center: build the menu, run front-counter orders and kitchen tickets by station, keep prep and stock at par, roster the crew, and sign off the nightly close.',
    version: '1.0.1',
    author: 'FormLogic',
    tags: ['burgers', 'kitchen', 'orders', 'restaurant', 'hospitality'],
  },

  // ────────────────────────────────────────────────────────────────────────
  // FORMS
  // ────────────────────────────────────────────────────────────────────────
  forms: [
    // ── 1. Menu Item ──────────────────────────────────────────────────────
    {
      packFormId: 'menu-item',
      title: 'Menu Item',
      icon: 'Sandwich',
      description:
        'Add a menu item with its category, price, prep station and ingredient build.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Menu Item',
          description: 'Set up what the kitchen sells: category, price, station and the build.',
          required: false,
          properties: {},
        },
        {
          id: 'item_name',
          type: 'short_text',
          label: 'Item Name',
          required: true,
          properties: { placeholder: 'e.g. Double Smash Stack' },
        },
        {
          id: 'category',
          type: 'dropdown',
          label: 'Category',
          required: false,
          properties: {
            options: [
              { id: 'burger', label: 'Burger', value: 'burger' },
              { id: 'side', label: 'Side', value: 'side' },
              { id: 'drink', label: 'Drink', value: 'drink' },
              { id: 'dessert', label: 'Dessert', value: 'dessert' },
              { id: 'combo', label: 'Combo', value: 'combo' },
            ],
          },
        },
        {
          id: 'base_price',
          type: 'number',
          label: 'Base Price ($)',
          required: true,
          properties: { placeholder: '12.50', min: 0 },
        },
        {
          id: 'prep_station',
          type: 'dropdown',
          label: 'Prep Station',
          required: false,
          properties: {
            options: [
              { id: 'grill', label: 'Grill', value: 'grill' },
              { id: 'fryer', label: 'Fryer', value: 'fryer' },
              { id: 'cold-station', label: 'Cold station', value: 'cold-station' },
              { id: 'drinks', label: 'Drinks', value: 'drinks' },
            ],
          },
        },
        {
          id: 'ingredients',
          type: 'checkboxes',
          label: 'Ingredients',
          required: false,
          properties: {
            options: [
              { id: 'beef-patty', label: 'Beef patty', value: 'beef-patty' },
              { id: 'chicken', label: 'Chicken', value: 'chicken' },
              { id: 'plant-patty', label: 'Plant patty', value: 'plant-patty' },
              { id: 'cheese', label: 'Cheese', value: 'cheese' },
              { id: 'bacon', label: 'Bacon', value: 'bacon' },
              { id: 'lettuce', label: 'Lettuce', value: 'lettuce' },
              { id: 'tomato', label: 'Tomato', value: 'tomato' },
              { id: 'pickles', label: 'Pickles', value: 'pickles' },
              { id: 'special-sauce', label: 'Special sauce', value: 'special-sauce' },
            ],
          },
        },
        {
          id: 'active',
          type: 'dropdown',
          label: 'Availability',
          required: false,
          properties: {
            options: [
              { id: 'active', label: 'Active', value: 'active' },
              { id: 'off-menu', label: 'Off menu', value: 'off-menu' },
            ],
          },
        },
        {
          id: 'photo',
          type: 'file_upload',
          label: 'Photo',
          required: false,
          properties: { acceptedFileTypes: ['.jpg', '.png'] },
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
            { id: 'k1', title: 'Menu items', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:menu-item', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Avg price', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:menu-item', viz: 'kpi', measure: { fn: 'avg', field: 'base_price' } } },
            { id: 'c1', title: 'By prep station', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:menu-item', viz: 'donut', groupBy: { field: 'prep_station', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c2', title: 'Items by category', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:menu-item', viz: 'bar', groupBy: { field: 'category', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent menu items', layout: { x: 6, y: 3, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:menu-item', titleField: 'item_name', subtitleField: 'category', limit: 6 } },
            { id: 'c3', title: 'New items over time', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:menu-item', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
          ],
        },
      },
    },

    // ── 2. Order ──────────────────────────────────────────────────────────
    {
      packFormId: 'order',
      title: 'Order',
      icon: 'Receipt',
      description:
        'Take a customer order with its type, items, priority and live status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Order',
          description: 'Get it on the board fast: who it is for, what they ordered, and how urgent.',
          required: false,
          properties: {},
        },
        {
          id: 'order_number',
          type: 'short_text',
          label: 'Order Number',
          required: true,
          properties: { placeholder: 'e.g. 118' },
        },
        {
          id: 'order_type',
          type: 'dropdown',
          label: 'Order Type',
          required: false,
          properties: {
            options: [
              { id: 'dine-in', label: 'Dine-in', value: 'dine-in' },
              { id: 'takeaway', label: 'Takeaway', value: 'takeaway' },
              { id: 'delivery', label: 'Delivery', value: 'delivery' },
            ],
          },
        },
        {
          id: 'customer_name',
          type: 'short_text',
          label: 'Customer Name',
          required: false,
          properties: { placeholder: 'First name is fine' },
        },
        {
          id: 'items_summary',
          type: 'long_text',
          label: 'Items Summary',
          required: false,
          properties: { placeholder: '2x Double Smash Stack, 1x loaded fries, 2x cola…' },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: false,
          properties: {
            options: [
              { id: 'new', label: 'New', value: 'new' },
              { id: 'preparing', label: 'Preparing', value: 'preparing' },
              { id: 'ready', label: 'Ready', value: 'ready' },
              { id: 'collected', label: 'Collected', value: 'collected' },
              { id: 'cancelled', label: 'Cancelled', value: 'cancelled' },
            ],
          },
        },
        {
          id: 'priority',
          type: 'dropdown',
          label: 'Priority',
          required: false,
          properties: {
            options: [
              { id: 'normal', label: 'Normal', value: 'normal' },
              { id: 'rush', label: 'Rush', value: 'rush' },
            ],
          },
        },
        {
          id: 'order_total',
          type: 'number',
          label: 'Order Total ($)',
          required: false,
          properties: { placeholder: '34.90', min: 0 },
        },
        {
          id: 'created_time',
          type: 'datetime',
          label: 'Created Time',
          required: false,
          properties: {},
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'No pickles, allergy notes, table number…' },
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
            { id: 'k1', title: 'Total orders', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:order', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Revenue', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:order', viz: 'kpi', measure: { fn: 'sum', field: 'order_total' }, filters: [{ field: 'status', op: 'ne', value: 'cancelled' }] } },
            { id: 'c1', title: 'By order type', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:order', viz: 'donut', groupBy: { field: 'order_type', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c2', title: 'Orders by status', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:order', viz: 'bar', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent orders', layout: { x: 6, y: 3, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:order', titleField: 'order_number', subtitleField: 'customer_name', limit: 6 } },
            { id: 'c3', title: 'Orders over time', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:order', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
          ],
        },
      },
    },
    // ── 3. Kitchen Ticket ─────────────────────────────────────────────────
    {
      packFormId: 'kitchen-ticket',
      title: 'Kitchen Ticket',
      icon: 'ChefHat',
      description:
        'Fire a ticket to a station and track it from queued to ready.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Kitchen Ticket',
          description: 'Fire the ticket to the right station and keep the pass moving.',
          required: false,
          properties: {},
        },
        {
          id: 'order',
          type: 'linked_record',
          label: 'Order',
          required: true,
          properties: { targetFormId: '@pack:order' },
        },
        {
          id: 'station',
          type: 'dropdown',
          label: 'Station',
          required: false,
          properties: {
            options: [
              { id: 'grill', label: 'Grill', value: 'grill' },
              { id: 'fryer', label: 'Fryer', value: 'fryer' },
              { id: 'assembly', label: 'Assembly', value: 'assembly' },
              { id: 'drinks', label: 'Drinks', value: 'drinks' },
            ],
          },
        },
        {
          id: 'ticket_items',
          type: 'long_text',
          label: 'Ticket Items',
          required: false,
          properties: { placeholder: '2x smash patty, 1x loaded fries…' },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: false,
          properties: {
            options: [
              { id: 'queued', label: 'Queued', value: 'queued' },
              { id: 'cooking', label: 'Cooking', value: 'cooking' },
              { id: 'ready', label: 'Ready', value: 'ready' },
              { id: 'held', label: 'Held', value: 'held' },
            ],
          },
        },
        {
          id: 'started_at',
          type: 'datetime',
          label: 'Started At',
          required: false,
          properties: {},
        },
        {
          id: 'completed_at',
          type: 'datetime',
          label: 'Completed At',
          required: false,
          properties: {},
        },
        {
          id: 'staff_member',
          type: 'linked_record',
          label: 'Staff Member',
          required: true,
          properties: { targetFormId: '@pack:staff-shift' },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Sub the bun, patty well done, remake…' },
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
            { id: 'k1', title: 'Total tickets', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Stations in use', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'kpi', measure: { fn: 'countDistinct', field: 'station' } } },
            { id: 'c1', title: 'Tickets over time', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Tickets by station', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'bar', groupBy: { field: 'station', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent tickets', layout: { x: 6, y: 3, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:kitchen-ticket', titleField: 'ticket_items', subtitleField: 'status', limit: 6 } },
            { id: 'c3', title: 'By status', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
          ],
        },
      },
    },

    // ── 4. Prep & Stock Item ──────────────────────────────────────────────
    {
      packFormId: 'prep-stock',
      title: 'Prep & Stock Item',
      icon: 'Boxes',
      description:
        'Track an ingredient count against its par level so nothing runs out mid-service.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Prep & Stock Item',
          description: 'Count it, compare it to par, and flag anything running low.',
          required: false,
          properties: {},
        },
        {
          id: 'ingredient',
          type: 'short_text',
          label: 'Ingredient',
          required: true,
          properties: { placeholder: 'e.g. Brioche buns' },
        },
        {
          id: 'category',
          type: 'dropdown',
          label: 'Category',
          required: false,
          properties: {
            options: [
              { id: 'bun', label: 'Bun', value: 'bun' },
              { id: 'patty', label: 'Patty', value: 'patty' },
              { id: 'sauce', label: 'Sauce', value: 'sauce' },
              { id: 'salad', label: 'Salad', value: 'salad' },
              { id: 'packaging', label: 'Packaging', value: 'packaging' },
              { id: 'drink', label: 'Drink', value: 'drink' },
            ],
          },
        },
        {
          id: 'opening_count',
          type: 'number',
          label: 'Opening Count',
          required: false,
          properties: { placeholder: '48', min: 0 },
        },
        {
          id: 'current_count',
          type: 'number',
          label: 'Current Count',
          required: false,
          properties: { placeholder: '24', min: 0 },
        },
        {
          id: 'par_level',
          type: 'number',
          label: 'Par Level',
          required: false,
          properties: { placeholder: '36', min: 0 },
        },
        {
          id: 'unit',
          type: 'dropdown',
          label: 'Unit',
          required: false,
          properties: {
            options: [
              { id: 'units', label: 'Units', value: 'units' },
              { id: 'kg', label: 'kg', value: 'kg' },
              { id: 'litres', label: 'Litres', value: 'litres' },
              { id: 'boxes', label: 'Boxes', value: 'boxes' },
            ],
          },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: false,
          properties: {
            options: [
              { id: 'ok', label: 'OK', value: 'ok' },
              { id: 'low', label: 'Low', value: 'low' },
              { id: 'out', label: 'Out', value: 'out' },
            ],
          },
        },
        {
          id: 'last_checked',
          type: 'datetime',
          label: 'Last Checked',
          required: false,
          properties: {},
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
            { id: 'k1', title: 'Stock lines', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:prep-stock', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'On hand', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:prep-stock', viz: 'kpi', measure: { fn: 'sum', field: 'current_count' } } },
            { id: 'k3', title: 'Par target', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:prep-stock', viz: 'kpi', measure: { fn: 'sum', field: 'par_level' } } },
            { id: 'c1', title: 'Lines by category', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:prep-stock', viz: 'bar', groupBy: { field: 'category', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Stock status', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:prep-stock', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'l1', title: 'Recent stock counts', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:prep-stock', titleField: 'ingredient', subtitleField: 'category', limit: 8 } },
          ],
        },
      },
    },
    // ── 5. Staff Shift ────────────────────────────────────────────────────
    {
      packFormId: 'staff-shift',
      title: 'Staff Shift',
      icon: 'Users',
      description:
        'Roster a crew member with their role, shift times and break status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Staff Shift',
          description: 'Put the crew on the board with times, role and break status.',
          required: false,
          properties: {},
        },
        {
          id: 'staff_member',
          type: 'short_text',
          label: 'Staff Member',
          required: true,
          properties: { placeholder: 'Full name' },
        },
        {
          id: 'role',
          type: 'dropdown',
          label: 'Role',
          required: false,
          properties: {
            options: [
              { id: 'grill', label: 'Grill', value: 'grill' },
              { id: 'front-counter', label: 'Front counter', value: 'front-counter' },
              { id: 'runner', label: 'Runner', value: 'runner' },
              { id: 'manager', label: 'Manager', value: 'manager' },
            ],
          },
        },
        {
          id: 'shift_date',
          type: 'date',
          label: 'Shift Date',
          required: false,
          properties: {},
        },
        {
          id: 'start_time',
          type: 'time',
          label: 'Start Time',
          required: false,
          properties: {},
        },
        {
          id: 'end_time',
          type: 'time',
          label: 'End Time',
          required: false,
          properties: {},
        },
        {
          id: 'break_taken',
          type: 'dropdown',
          label: 'Break Taken',
          required: false,
          properties: {
            options: [
              { id: 'yes', label: 'Yes', value: 'yes' },
              { id: 'not-yet', label: 'Not yet', value: 'not-yet' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Cover, training, finishing early…' },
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
            { id: 'k1', title: 'Total shifts', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:staff-shift', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Crew rostered', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:staff-shift', viz: 'kpi', measure: { fn: 'countDistinct', field: 'staff_member' } } },
            { id: 'c1', title: 'Break status', layout: { x: 6, y: 0, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:staff-shift', viz: 'donut', groupBy: { field: 'break_taken', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c2', title: 'Shifts by role', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:staff-shift', viz: 'bar', groupBy: { field: 'role', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'l1', title: 'Recent shifts', layout: { x: 6, y: 3, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:staff-shift', titleField: 'staff_member', subtitleField: 'role', limit: 6 } },
            { id: 'c3', title: 'Shifts over time', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:staff-shift', viz: 'area', groupBy: { field: 'shift_date', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
          ],
        },
      },
    },

    // ── 6. Daily Close ────────────────────────────────────────────────────
    {
      packFormId: 'daily-close',
      title: 'Daily Close',
      icon: 'ClipboardCheck',
      description:
        'Sign off the trading day with takings by payment type and the cleaning checklist.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Daily Close',
          description: 'Count the tills, tick off cleaning, note issues, and sign off the day.',
          required: false,
          properties: {},
        },
        {
          id: 'close_date',
          type: 'date',
          label: 'Date',
          required: true,
          properties: {},
        },
        {
          id: 'cash_total',
          type: 'number',
          label: 'Cash Total ($)',
          required: false,
          properties: { placeholder: '1450', min: 0 },
        },
        {
          id: 'eftpos_total',
          type: 'number',
          label: 'EFTPOS Total ($)',
          required: false,
          properties: { placeholder: '2380', min: 0 },
        },
        {
          id: 'delivery_total',
          type: 'number',
          label: 'Delivery Total ($)',
          required: false,
          properties: { placeholder: '640', min: 0 },
        },
        {
          id: 'waste_notes',
          type: 'long_text',
          label: 'Waste Notes',
          required: false,
          properties: { placeholder: 'What got binned and why…' },
        },
        {
          id: 'cleaning_completed',
          type: 'checkboxes',
          label: 'Cleaning Completed',
          required: false,
          properties: {
            options: [
              { id: 'grill-scraped', label: 'Grill scraped', value: 'grill-scraped' },
              { id: 'fryer-oil', label: 'Fryer oil filtered', value: 'fryer-oil' },
              { id: 'benches', label: 'Benches sanitised', value: 'benches' },
              { id: 'cool-room', label: 'Cool room checked', value: 'cool-room' },
              { id: 'floors', label: 'Floors done', value: 'floors' },
              { id: 'bins', label: 'Bins out', value: 'bins' },
            ],
          },
        },
        {
          id: 'manager',
          type: 'short_text',
          label: 'Manager',
          required: false,
          properties: { placeholder: 'Who signed off the close' },
        },
        {
          id: 'issues',
          type: 'long_text',
          label: 'Issues',
          required: false,
          properties: { placeholder: 'Till discrepancies, equipment faults, complaints…' },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: false,
          properties: {
            options: [
              { id: 'draft', label: 'Draft', value: 'draft' },
              { id: 'submitted', label: 'Submitted', value: 'submitted' },
              { id: 'reviewed', label: 'Reviewed', value: 'reviewed' },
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
            { id: 'k1', title: 'Closes logged', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:daily-close', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Cash taken', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:daily-close', viz: 'kpi', measure: { fn: 'sum', field: 'cash_total' } } },
            { id: 'k3', title: 'EFTPOS taken', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:daily-close', viz: 'kpi', measure: { fn: 'sum', field: 'eftpos_total' } } },
            { id: 'c1', title: 'Cash over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:daily-close', viz: 'area', groupBy: { field: 'close_date', bucket: 'month' }, measure: { fn: 'sum', field: 'cash_total' }, seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Closes by status', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:daily-close', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'l1', title: 'Recent closes', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:daily-close', titleField: 'close_date', subtitleField: 'manager', limit: 8 } },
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
      packAppId: 'grillstack',
      name: 'GrillStack',
      description:
        'A burger shop operations hub: watch live orders and the kitchen pass, keep stock at par, roster the crew and sign off the nightly close from one dashboard.',
      settings: { icon: 'Flame' },
      theme: {
        primaryColor: '#ea580c',
        backgroundColor: '#0f172a',
        textColor: '#f8fafc',
        fontFamily: 'Inter',
        borderRadius: 'medium',
      },
      forms: [
        { packFormId: 'menu-item', displayName: 'Menu Items', sortOrder: 1, isVisible: true },
        { packFormId: 'order', displayName: 'Orders', sortOrder: 2, isVisible: true },
        { packFormId: 'kitchen-ticket', displayName: 'Kitchen Tickets', sortOrder: 3, isVisible: true },
        { packFormId: 'prep-stock', displayName: 'Prep & Stock', sortOrder: 4, isVisible: true },
        { packFormId: 'staff-shift', displayName: 'Staff Shifts', sortOrder: 5, isVisible: true },
        { packFormId: 'daily-close', displayName: 'Daily Close', sortOrder: 6, isVisible: true },
      ],
      customScreen: {
        enabled: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Orders', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:order', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Revenue', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:order', viz: 'kpi', measure: { fn: 'sum', field: 'order_total' }, filters: [{ field: 'status', op: 'ne', value: 'cancelled' }] } },
            { id: 'k3', title: 'Kitchen tickets', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k4', title: 'Stock lines', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:prep-stock', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'c1', title: 'Revenue over time', layout: { x: 0, y: 1, w: 8, h: 3 }, kind: 'report', spec: { formId: '@pack:order', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'sum', field: 'order_total' }, filters: [{ field: 'status', op: 'ne', value: 'cancelled' }], seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Orders by type', layout: { x: 8, y: 1, w: 4, h: 3 }, kind: 'report', spec: { formId: '@pack:order', viz: 'donut', groupBy: { field: 'order_type', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c3', title: 'Kitchen load by station', layout: { x: 0, y: 4, w: 8, h: 3 }, kind: 'report', spec: { formId: '@pack:kitchen-ticket', viz: 'bar', groupBy: { field: 'station', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'act1', title: 'Recent activity', layout: { x: 8, y: 4, w: 4, h: 3 }, kind: 'activity' },
            { id: 'a1', title: 'Quick actions', layout: { x: 0, y: 7, w: 12, h: 1 }, kind: 'actions' },
          ],
        },
      },
      roles: [
        {
          name: 'Shop Owner',
          description: 'Full access to every GrillStack form.',
          permissions: [
            { packFormId: 'menu-item', permission: 'submit_responses' },
            { packFormId: 'menu-item', permission: 'view_all_responses' },
            { packFormId: 'menu-item', permission: 'edit_responses' },
            { packFormId: 'menu-item', permission: 'delete_responses' },
            { packFormId: 'menu-item', permission: 'export_responses' },
            { packFormId: 'order', permission: 'submit_responses' },
            { packFormId: 'order', permission: 'view_all_responses' },
            { packFormId: 'order', permission: 'edit_responses' },
            { packFormId: 'order', permission: 'delete_responses' },
            { packFormId: 'order', permission: 'export_responses' },
            { packFormId: 'kitchen-ticket', permission: 'submit_responses' },
            { packFormId: 'kitchen-ticket', permission: 'view_all_responses' },
            { packFormId: 'kitchen-ticket', permission: 'edit_responses' },
            { packFormId: 'kitchen-ticket', permission: 'delete_responses' },
            { packFormId: 'kitchen-ticket', permission: 'export_responses' },
            { packFormId: 'prep-stock', permission: 'submit_responses' },
            { packFormId: 'prep-stock', permission: 'view_all_responses' },
            { packFormId: 'prep-stock', permission: 'edit_responses' },
            { packFormId: 'prep-stock', permission: 'delete_responses' },
            { packFormId: 'prep-stock', permission: 'export_responses' },
            { packFormId: 'staff-shift', permission: 'submit_responses' },
            { packFormId: 'staff-shift', permission: 'view_all_responses' },
            { packFormId: 'staff-shift', permission: 'edit_responses' },
            { packFormId: 'staff-shift', permission: 'delete_responses' },
            { packFormId: 'staff-shift', permission: 'export_responses' },
            { packFormId: 'daily-close', permission: 'submit_responses' },
            { packFormId: 'daily-close', permission: 'view_all_responses' },
            { packFormId: 'daily-close', permission: 'edit_responses' },
            { packFormId: 'daily-close', permission: 'delete_responses' },
            { packFormId: 'daily-close', permission: 'export_responses' },
          ],
        },
        {
          name: 'Shift Manager',
          description: 'Runs the service: orders, tickets, stock, the roster and the nightly close.',
          permissions: [
            { packFormId: 'menu-item', permission: 'view_all_responses' },
            { packFormId: 'menu-item', permission: 'edit_responses' },
            { packFormId: 'order', permission: 'submit_responses' },
            { packFormId: 'order', permission: 'view_all_responses' },
            { packFormId: 'order', permission: 'edit_responses' },
            { packFormId: 'kitchen-ticket', permission: 'submit_responses' },
            { packFormId: 'kitchen-ticket', permission: 'view_all_responses' },
            { packFormId: 'kitchen-ticket', permission: 'edit_responses' },
            { packFormId: 'prep-stock', permission: 'submit_responses' },
            { packFormId: 'prep-stock', permission: 'view_all_responses' },
            { packFormId: 'prep-stock', permission: 'edit_responses' },
            { packFormId: 'staff-shift', permission: 'submit_responses' },
            { packFormId: 'staff-shift', permission: 'view_all_responses' },
            { packFormId: 'staff-shift', permission: 'edit_responses' },
            { packFormId: 'daily-close', permission: 'submit_responses' },
            { packFormId: 'daily-close', permission: 'view_all_responses' },
            { packFormId: 'daily-close', permission: 'edit_responses' },
          ],
        },
        {
          name: 'Grill Crew',
          description: 'Kitchen crew who work the pass, update tickets and log stock counts.',
          permissions: [
            { packFormId: 'menu-item', permission: 'view_all_responses' },
            { packFormId: 'order', permission: 'view_all_responses' },
            { packFormId: 'order', permission: 'edit_responses' },
            { packFormId: 'kitchen-ticket', permission: 'submit_responses' },
            { packFormId: 'kitchen-ticket', permission: 'view_all_responses' },
            { packFormId: 'kitchen-ticket', permission: 'edit_responses' },
            { packFormId: 'prep-stock', permission: 'submit_responses' },
            { packFormId: 'prep-stock', permission: 'view_all_responses' },
            { packFormId: 'staff-shift', permission: 'view_all_responses' },
          ],
        },
      ],
      reports: [
        {
          reportId: 'orders-count',
          kind: 'chart' as const,
          name: 'Orders',
          description: 'Total number of orders taken.',
          spec: {
            formId: '@pack:order',
            viz: 'kpi' as const,
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'orders-by-type',
          kind: 'chart' as const,
          name: 'Orders by type',
          description: 'Order counts split across dine-in, takeaway and delivery.',
          spec: {
            formId: '@pack:order',
            viz: 'bar' as const,
            groupBy: { field: 'order_type' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'orders-over-time',
          kind: 'chart' as const,
          name: 'Orders over time',
          description: 'Monthly trend of orders landing on the board.',
          spec: {
            formId: '@pack:order',
            viz: 'line' as const,
            groupBy: { field: '__submitted_at', bucket: 'month' as const },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'revenue-total',
          kind: 'chart' as const,
          name: 'Revenue',
          description: 'Total of all orders, leaving out cancelled ones.',
          spec: {
            formId: '@pack:order',
            viz: 'kpi' as const,
            measure: { fn: 'sum' as const, field: 'order_total' }, filters: [{ field: 'status', op: 'ne' as const, value: 'cancelled' }],
          },
        },
        {
          reportId: 'tickets-by-station',
          kind: 'chart' as const,
          name: 'Tickets by station',
          description: 'Kitchen ticket counts by station, showing where the load lands.',
          spec: {
            formId: '@pack:kitchen-ticket',
            viz: 'bar' as const,
            groupBy: { field: 'station' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'prep-by-status',
          kind: 'chart' as const,
          name: 'Prep items by status',
          description: 'Stock lines grouped by OK, low and out.',
          spec: {
            formId: '@pack:prep-stock',
            viz: 'bar' as const,
            groupBy: { field: 'status' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'tickets-by-order-type',
          kind: 'chart' as const,
          name: 'Kitchen load by order type',
          description: 'Kitchen tickets joined to their order, grouped by order type.',
          spec: {
            formId: '@pack:kitchen-ticket',
            viz: 'bar' as const,
            joins: [{ via: 'order', formId: '@pack:order', type: 'left' as const }],
            groupBy: { field: '@pack:order::order_type' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'grillstack-overview',
          kind: 'document' as const,
          name: 'Kitchen command overview',
          description: 'High-level summary of orders, kitchen load, revenue and stock health.',
          blocks: [
            {
              kind: 'text' as const,
              title: 'Kitchen command overview',
              body: 'This report summarises how the shop is trading: how many orders are landing and through which channel, what the kitchen pass is carrying by station, the revenue those orders generate, and where prep stock stands against par. Use it for the weekly ops review and to spot channel or station bottlenecks early.',
            },
            { kind: 'report' as const, reportId: 'orders-count', caption: 'Total orders taken across all channels.' },
            { kind: 'report' as const, reportId: 'orders-by-type', caption: 'Where orders come from: dine-in, takeaway and delivery.' },
            { kind: 'report' as const, reportId: 'orders-over-time', caption: 'Month-by-month order volume.' },
            { kind: 'report' as const, reportId: 'revenue-total', caption: 'Revenue summed across all orders.' },
            { kind: 'report' as const, reportId: 'tickets-by-station', caption: 'Kitchen ticket load by station.' },
            { kind: 'report' as const, reportId: 'tickets-by-order-type', caption: 'Kitchen load split by the order channel it serves.' },
            { kind: 'report' as const, reportId: 'prep-by-status', caption: 'Stock lines at OK, low and out.' },
          ],
        },
      ],
    },
  ],
};

export default grillStackPack;

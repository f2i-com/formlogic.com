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
  primaryColor: '#0d9488',
  backgroundColor: '#ffffff',
  textColor: '#1f2937',
  fontFamily: 'Inter',
  borderRadius: 'medium',
};

// ── Pack data ───────────────────────────────────────────────────────────────

export const venueOpsPack: PackData = {
  formatVersion: 1,
  packMeta: {
    id: 'venueops-venue-hire',
    name: 'VenueOps — Venue Hire & Booking Manager',
    description:
      'Run a hire venue — halls, studios, sports courts and meeting rooms: list your spaces, take bookings, plan room setups, record payments and log incidents or damage, all linked together.',
    version: '1.0.1',
    author: 'FormLogic',
    tags: ['venues', 'bookings', 'events', 'hire', 'facilities'],
  },

  // ────────────────────────────────────────────────────────────────────────
  // FORMS
  // ────────────────────────────────────────────────────────────────────────
  forms: [
    // ── 1. Space ──────────────────────────────────────────────────────────
    {
      packFormId: 'space',
      title: 'Space',
      icon: 'Building2',
      description:
        'List a hireable space with its capacity, hourly rate, features and availability status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Space',
          description: 'Add a space to the catalogue so it can be priced, booked and tracked.',
          required: false,
          properties: {},
        },
        {
          id: 'space_name',
          type: 'short_text',
          label: 'Space Name',
          required: true,
          properties: { placeholder: 'e.g. Main Hall, Studio 2, Court A' },
        },
        {
          id: 'capacity',
          type: 'number',
          label: 'Capacity',
          required: false,
          properties: { placeholder: '80', min: 1 },
        },
        {
          id: 'space_type',
          type: 'dropdown',
          label: 'Space Type',
          required: false,
          properties: {
            options: [
              { id: 'hall', label: 'Hall', value: 'hall' },
              { id: 'meeting-room', label: 'Meeting room', value: 'meeting-room' },
              { id: 'studio', label: 'Studio', value: 'studio' },
              { id: 'sports-court', label: 'Sports court', value: 'sports-court' },
              { id: 'outdoor-area', label: 'Outdoor area', value: 'outdoor-area' },
            ],
          },
        },
        {
          id: 'hourly_rate',
          type: 'number',
          label: 'Hourly Rate ($)',
          required: false,
          properties: { placeholder: '60', min: 0 },
        },
        {
          id: 'features',
          type: 'checkboxes',
          label: 'Features',
          required: false,
          properties: {
            options: [
              { id: 'av-system', label: 'AV system', value: 'av-system' },
              { id: 'kitchen-access', label: 'Kitchen access', value: 'kitchen-access' },
              { id: 'stage', label: 'Stage', value: 'stage' },
              { id: 'parking', label: 'Parking', value: 'parking' },
              { id: 'wheelchair-access', label: 'Wheelchair access', value: 'wheelchair-access' },
              { id: 'wifi', label: 'Wi-Fi', value: 'wifi' },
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
              { id: 'available', label: 'Available', value: 'available' },
              { id: 'maintenance', label: 'Maintenance', value: 'maintenance' },
              { id: 'retired', label: 'Retired', value: 'retired' },
            ],
          },
        },
        {
          id: 'photo',
          type: 'file_upload',
          label: 'Photo',
          required: false,
          properties: { acceptedFileTypes: ['.jpg', '.png', '.webp'] },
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
            { id: 'k1', title: 'Spaces', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:space', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Available', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:space', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'available' }] } },
            { id: 'k3', title: 'Total capacity', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:space', viz: 'kpi', measure: { fn: 'sum', field: 'capacity' } } },
            { id: 'k4', title: 'Avg hourly rate', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:space', viz: 'kpi', measure: { fn: 'avg', field: 'hourly_rate' } } },
            { id: 'c1', title: 'Spaces by type', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:space', viz: 'bar', groupBy: { field: 'space_type', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'By status', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:space', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'l1', title: 'Recent spaces', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:space', titleField: 'space_name', subtitleField: 'space_type', limit: 8 } },
          ],
        },
      },
    },

    // ── 2. Client ─────────────────────────────────────────────────────────
    {
      packFormId: 'client',
      title: 'Client',
      icon: 'Users',
      description:
        'Add a hirer with their organisation and contact details.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Client',
          description: 'Capture the hirer details so bookings and payments stay linked to the right person.',
          required: false,
          properties: {},
        },
        {
          id: 'client_name',
          type: 'short_text',
          label: 'Client Name',
          required: true,
          properties: { placeholder: 'Full name' },
        },
        {
          id: 'organisation',
          type: 'short_text',
          label: 'Organisation',
          required: false,
          properties: { placeholder: 'Club, company or community group' },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email Address',
          required: false,
          properties: { placeholder: 'you@example.com' },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone Number',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Regular hire nights, access requirements, invoicing preferences…' },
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
            { id: 'k1', title: 'Clients', layout: { x: 0, y: 0, w: 4, h: 1 }, kind: 'report', spec: { formId: '@pack:client', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Organisations', layout: { x: 4, y: 0, w: 4, h: 1 }, kind: 'report', spec: { formId: '@pack:client', viz: 'kpi', measure: { fn: 'countDistinct', field: 'organisation' } } },
            { id: 'k3', title: 'New this month', layout: { x: 8, y: 0, w: 4, h: 1 }, kind: 'report', spec: { formId: '@pack:client', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: '__submitted_at', op: 'this_month' }] } },
            { id: 'c1', title: 'Top organisations', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:client', viz: 'bar', groupBy: { field: 'organisation', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'New clients over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:client', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent clients', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:client', titleField: 'client_name', subtitleField: 'organisation', limit: 8 } },
          ],
        },
      },
    },
    // ── 3. Booking ────────────────────────────────────────────────────────
    {
      packFormId: 'booking',
      title: 'Booking',
      icon: 'CalendarCheck',
      description:
        'Take a booking for a space with the date, times, purpose, status and hire amount.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Booking',
          description: 'Book a space for a client with the date, times and purpose of the hire.',
          required: false,
          properties: {},
        },
        {
          id: 'space',
          type: 'linked_record',
          label: 'Space',
          required: true,
          properties: { targetFormId: '@pack:space' },
        },
        {
          id: 'client_name',
          type: 'short_text',
          label: 'Client Name',
          required: true,
          properties: { placeholder: 'Who is hiring the space' },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email Address',
          required: false,
          properties: { placeholder: 'you@example.com' },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone Number',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'booking_date',
          type: 'date',
          label: 'Booking Date',
          required: true,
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
          id: 'purpose',
          type: 'dropdown',
          label: 'Purpose',
          required: false,
          properties: {
            options: [
              { id: 'party-celebration', label: 'Party or celebration', value: 'party-celebration' },
              { id: 'meeting', label: 'Meeting', value: 'meeting' },
              { id: 'class-workshop', label: 'Class or workshop', value: 'class-workshop' },
              { id: 'sport', label: 'Sport', value: 'sport' },
              { id: 'performance', label: 'Performance', value: 'performance' },
              { id: 'community-event', label: 'Community event', value: 'community-event' },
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
              { id: 'enquiry', label: 'Enquiry', value: 'enquiry' },
              { id: 'confirmed', label: 'Confirmed', value: 'confirmed' },
              { id: 'paid', label: 'Paid', value: 'paid' },
              { id: 'completed', label: 'Completed', value: 'completed' },
              { id: 'cancelled', label: 'Cancelled', value: 'cancelled' },
            ],
          },
        },
        {
          id: 'amount',
          type: 'number',
          label: 'Amount ($)',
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
            { id: 'k1', title: 'Bookings', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Confirmed', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'confirmed' }] } },
            { id: 'k3', title: 'Hire value', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'kpi', measure: { fn: 'sum', field: 'amount' } } },
            { id: 'k4', title: 'Avg booking', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'kpi', measure: { fn: 'avg', field: 'amount' } } },
            { id: 'c1', title: 'By purpose', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'bar', groupBy: { field: 'purpose', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'By status', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'c3', title: 'Bookings over time', layout: { x: 0, y: 4, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'area', groupBy: { field: 'booking_date', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent bookings', layout: { x: 6, y: 4, w: 6, h: 3 }, kind: 'list', list: { formId: '@pack:booking', titleField: 'client_name', subtitleField: 'purpose', limit: 8 } },
          ],
        },
      },
    },

    // ── 4. Setup Requirement ──────────────────────────────────────────────
    {
      packFormId: 'setup-requirement',
      title: 'Setup Requirement',
      icon: 'ListChecks',
      description:
        'Plan the room setup for a booking: layout, equipment, catering and completion status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'Setup Sheet',
          description: 'Tell the crew how the room should be set before the doors open.',
          required: false,
          properties: {},
        },
        {
          id: 'booking',
          type: 'linked_record',
          label: 'Booking',
          required: true,
          properties: { targetFormId: '@pack:booking' },
        },
        {
          id: 'layout',
          type: 'dropdown',
          label: 'Layout',
          required: false,
          properties: {
            options: [
              { id: 'theatre', label: 'Theatre', value: 'theatre' },
              { id: 'classroom', label: 'Classroom', value: 'classroom' },
              { id: 'banquet', label: 'Banquet', value: 'banquet' },
              { id: 'empty', label: 'Empty', value: 'empty' },
              { id: 'custom', label: 'Custom', value: 'custom' },
            ],
          },
        },
        {
          id: 'equipment',
          type: 'checkboxes',
          label: 'Equipment',
          required: false,
          properties: {
            options: [
              { id: 'chairs', label: 'Chairs', value: 'chairs' },
              { id: 'tables', label: 'Tables', value: 'tables' },
              { id: 'projector', label: 'Projector', value: 'projector' },
              { id: 'pa-system', label: 'PA system', value: 'pa-system' },
              { id: 'whiteboard', label: 'Whiteboard', value: 'whiteboard' },
              { id: 'stage-risers', label: 'Stage risers', value: 'stage-risers' },
            ],
          },
        },
        {
          id: 'catering_required',
          type: 'dropdown',
          label: 'Catering Required',
          required: false,
          properties: {
            options: [
              { id: 'yes', label: 'Yes', value: 'yes' },
              { id: 'no', label: 'No', value: 'no' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Head table at the north end, aisle down the middle, urn on at 6pm…' },
        },
        {
          id: 'setup_complete',
          type: 'dropdown',
          label: 'Setup Complete',
          required: false,
          properties: {
            options: [
              { id: 'yes', label: 'Yes', value: 'yes' },
              { id: 'not-yet', label: 'Not yet', value: 'not-yet' },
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
            { id: 'k1', title: 'Setup sheets', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:setup-requirement', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Ready', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:setup-requirement', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'setup_complete', op: 'eq', value: 'yes' }] } },
            { id: 'k3', title: 'To do', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:setup-requirement', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'setup_complete', op: 'eq', value: 'not-yet' }] } },
            { id: 'k4', title: 'Catering', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:setup-requirement', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'catering_required', op: 'eq', value: 'yes' }] } },
            { id: 'c1', title: 'By layout', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:setup-requirement', viz: 'bar', groupBy: { field: 'layout', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Completion status', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:setup-requirement', viz: 'donut', groupBy: { field: 'setup_complete', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'l1', title: 'Recent setup sheets', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:setup-requirement', titleField: 'layout', subtitleField: 'setup_complete', limit: 8 } },
          ],
        },
      },
    },
    // ── 5. Incident & Damage Report ───────────────────────────────────────
    {
      packFormId: 'incident',
      title: 'Incident & Damage Report',
      icon: 'ShieldAlert',
      description:
        'Log damage or an incident against a booking with a cost estimate and status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'Incident & Damage Report',
          description: 'Record what happened so damage gets assessed, costed and closed out.',
          required: false,
          properties: {},
        },
        {
          id: 'booking',
          type: 'linked_record',
          label: 'Booking',
          required: true,
          properties: { targetFormId: '@pack:booking' },
        },
        {
          id: 'incident_type',
          type: 'dropdown',
          label: 'Incident Type',
          required: false,
          properties: {
            options: [
              { id: 'damage', label: 'Damage', value: 'damage' },
              { id: 'noise-complaint', label: 'Noise complaint', value: 'noise-complaint' },
              { id: 'overstay', label: 'Overstay', value: 'overstay' },
              { id: 'cleaning-issue', label: 'Cleaning issue', value: 'cleaning-issue' },
              { id: 'safety', label: 'Safety', value: 'safety' },
            ],
          },
        },
        {
          id: 'description',
          type: 'long_text',
          label: 'Description',
          required: true,
          properties: { placeholder: 'What happened, where in the venue, and who was involved…' },
        },
        {
          id: 'cost_estimate',
          type: 'number',
          label: 'Cost Estimate ($)',
          required: false,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'photo',
          type: 'file_upload',
          label: 'Photo',
          required: false,
          properties: { acceptedFileTypes: ['.jpg', '.png', '.webp'] },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: false,
          properties: {
            options: [
              { id: 'reported', label: 'Reported', value: 'reported' },
              { id: 'assessing', label: 'Assessing', value: 'assessing' },
              { id: 'invoiced', label: 'Invoiced', value: 'invoiced' },
              { id: 'closed', label: 'Closed', value: 'closed' },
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
            { id: 'k1', title: 'Incidents', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:incident', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Open', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:incident', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'ne', value: 'closed' }] } },
            { id: 'k3', title: 'Cost exposure', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:incident', viz: 'kpi', measure: { fn: 'sum', field: 'cost_estimate' } } },
            { id: 'k4', title: 'Closed', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:incident', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'closed' }] } },
            { id: 'c1', title: 'By type', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:incident', viz: 'bar', groupBy: { field: 'incident_type', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'By status', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:incident', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'l1', title: 'Recent incidents', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:incident', titleField: 'incident_type', subtitleField: 'status', limit: 8 } },
          ],
        },
      },
    },

    // ── 6. Payment ────────────────────────────────────────────────────────
    {
      packFormId: 'payment',
      title: 'Payment',
      icon: 'Banknote',
      description:
        'Record a payment against a booking with the amount, date, method and status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'Record Payment',
          description: 'Log money received against a booking so the ledger stays current.',
          required: false,
          properties: {},
        },
        {
          id: 'booking',
          type: 'linked_record',
          label: 'Booking',
          required: true,
          properties: { targetFormId: '@pack:booking' },
        },
        {
          id: 'amount',
          type: 'number',
          label: 'Amount ($)',
          required: true,
          properties: { placeholder: '0.00', min: 0 },
        },
        {
          id: 'payment_date',
          type: 'date',
          label: 'Payment Date',
          required: false,
          properties: {},
        },
        {
          id: 'method',
          type: 'dropdown',
          label: 'Method',
          required: false,
          properties: {
            options: [
              { id: 'card', label: 'Card', value: 'card' },
              { id: 'bank-transfer', label: 'Bank transfer', value: 'bank-transfer' },
              { id: 'cash', label: 'Cash', value: 'cash' },
              { id: 'invoice', label: 'Invoice', value: 'invoice' },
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
              { id: 'paid', label: 'Paid', value: 'paid' },
              { id: 'pending', label: 'Pending', value: 'pending' },
              { id: 'refunded', label: 'Refunded', value: 'refunded' },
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
            { id: 'k1', title: 'Collected', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'eq', value: 'paid' }] } },
            { id: 'k2', title: 'Payments', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k3', title: 'Pending', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'pending' }] } },
            { id: 'k4', title: 'Refunded', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'refunded' }] } },
            { id: 'c1', title: 'By method', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'bar', groupBy: { field: 'method', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Revenue over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'area', groupBy: { field: 'payment_date', bucket: 'month' }, measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'eq', value: 'paid' }], seriesSort: 'label', limit: 12 } },
            { id: 'l1', title: 'Recent payments', layout: { x: 0, y: 4, w: 12, h: 3 }, kind: 'list', list: { formId: '@pack:payment', titleField: 'method', subtitleField: 'status', limit: 8 } },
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
      packAppId: 'venueops',
      name: 'VenueOps',
      description:
        'A venue hire hub: list your spaces, take and confirm bookings, plan room setups, collect payments and log incidents — with the whole diary on one dashboard.',
      settings: { icon: 'DoorOpen' },
      theme: {
        primaryColor: '#0d9488',
        backgroundColor: '#0f172a',
        textColor: '#f8fafc',
        fontFamily: 'Inter',
        borderRadius: 'medium',
      },
      forms: [
        { packFormId: 'space', displayName: 'Spaces', sortOrder: 1, isVisible: true },
        { packFormId: 'client', displayName: 'Clients', sortOrder: 2, isVisible: true },
        { packFormId: 'booking', displayName: 'Bookings', sortOrder: 3, isVisible: true },
        { packFormId: 'setup-requirement', displayName: 'Setup Requirements', sortOrder: 4, isVisible: true },
        { packFormId: 'incident', displayName: 'Incidents & Damage', sortOrder: 5, isVisible: true },
        { packFormId: 'payment', displayName: 'Payments', sortOrder: 6, isVisible: true },
      ],
      customScreen: {
        enabled: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Spaces', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:space', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Bookings', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k3', title: 'Awaiting payment', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'eq', value: 'pending' }] } },
            { id: 'k4', title: 'Collected', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:payment', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'eq', value: 'paid' }] } },
            { id: 'c1', title: 'Bookings over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'area', groupBy: { field: 'booking_date', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Bookings by space', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:booking', viz: 'bar', joins: [{ via: 'space', formId: '@pack:space', type: 'left' }], groupBy: { field: '@pack:space::space_name', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'a1', title: 'Quick actions', layout: { x: 0, y: 4, w: 12, h: 1 }, kind: 'actions' },
            { id: 'l1', title: 'Recent bookings', layout: { x: 0, y: 5, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:booking', titleField: 'client_name', subtitleField: 'purpose', limit: 8 } },
            { id: 'v1', title: 'Recent activity', layout: { x: 8, y: 5, w: 4, h: 3 }, kind: 'activity' },
          ],
        },
      },
      roles: [
        {
          name: 'Venue Manager',
          description: 'Full access to every VenueOps form.',
          permissions: [
            { packFormId: 'space', permission: 'submit_responses' },
            { packFormId: 'space', permission: 'view_all_responses' },
            { packFormId: 'space', permission: 'edit_responses' },
            { packFormId: 'space', permission: 'delete_responses' },
            { packFormId: 'space', permission: 'export_responses' },
            { packFormId: 'client', permission: 'submit_responses' },
            { packFormId: 'client', permission: 'view_all_responses' },
            { packFormId: 'client', permission: 'edit_responses' },
            { packFormId: 'client', permission: 'delete_responses' },
            { packFormId: 'client', permission: 'export_responses' },
            { packFormId: 'booking', permission: 'submit_responses' },
            { packFormId: 'booking', permission: 'view_all_responses' },
            { packFormId: 'booking', permission: 'edit_responses' },
            { packFormId: 'booking', permission: 'delete_responses' },
            { packFormId: 'booking', permission: 'export_responses' },
            { packFormId: 'setup-requirement', permission: 'submit_responses' },
            { packFormId: 'setup-requirement', permission: 'view_all_responses' },
            { packFormId: 'setup-requirement', permission: 'edit_responses' },
            { packFormId: 'setup-requirement', permission: 'delete_responses' },
            { packFormId: 'setup-requirement', permission: 'export_responses' },
            { packFormId: 'incident', permission: 'submit_responses' },
            { packFormId: 'incident', permission: 'view_all_responses' },
            { packFormId: 'incident', permission: 'edit_responses' },
            { packFormId: 'incident', permission: 'delete_responses' },
            { packFormId: 'incident', permission: 'export_responses' },
            { packFormId: 'payment', permission: 'submit_responses' },
            { packFormId: 'payment', permission: 'view_all_responses' },
            { packFormId: 'payment', permission: 'edit_responses' },
            { packFormId: 'payment', permission: 'delete_responses' },
            { packFormId: 'payment', permission: 'export_responses' },
          ],
        },
        {
          name: 'Bookings Coordinator',
          description: 'Front desk staff who answer enquiries, take bookings and record payments.',
          permissions: [
            { packFormId: 'space', permission: 'view_all_responses' },
            { packFormId: 'client', permission: 'submit_responses' },
            { packFormId: 'client', permission: 'view_all_responses' },
            { packFormId: 'client', permission: 'edit_responses' },
            { packFormId: 'booking', permission: 'submit_responses' },
            { packFormId: 'booking', permission: 'view_all_responses' },
            { packFormId: 'booking', permission: 'edit_responses' },
            { packFormId: 'setup-requirement', permission: 'submit_responses' },
            { packFormId: 'setup-requirement', permission: 'view_all_responses' },
            { packFormId: 'payment', permission: 'submit_responses' },
            { packFormId: 'payment', permission: 'view_all_responses' },
          ],
        },
        {
          name: 'Facilities Crew',
          description: 'Setup and maintenance crew who prepare rooms and report damage.',
          permissions: [
            { packFormId: 'space', permission: 'view_all_responses' },
            { packFormId: 'booking', permission: 'view_all_responses' },
            { packFormId: 'setup-requirement', permission: 'submit_responses' },
            { packFormId: 'setup-requirement', permission: 'view_all_responses' },
            { packFormId: 'setup-requirement', permission: 'edit_responses' },
            { packFormId: 'incident', permission: 'submit_responses' },
            { packFormId: 'incident', permission: 'view_all_responses' },
            { packFormId: 'incident', permission: 'edit_responses' },
          ],
        },
      ],
      reports: [
        {
          reportId: 'bookings-total',
          kind: 'chart' as const,
          name: 'Bookings',
          description: 'Total number of bookings taken across the venue.',
          spec: {
            formId: '@pack:booking',
            viz: 'kpi' as const,
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'bookings-by-purpose',
          kind: 'chart' as const,
          name: 'Bookings by purpose',
          description: 'What the venue gets hired for, by booking purpose.',
          spec: {
            formId: '@pack:booking',
            viz: 'bar' as const,
            groupBy: { field: 'purpose' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'bookings-over-time',
          kind: 'chart' as const,
          name: 'Bookings over time',
          description: 'Monthly trend of bookings taken.',
          spec: {
            formId: '@pack:booking',
            viz: 'line' as const,
            groupBy: { field: '__submitted_at', bucket: 'month' as const },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'revenue-total',
          kind: 'chart' as const,
          name: 'Revenue',
          description: 'Total of the payments marked paid.',
          spec: {
            formId: '@pack:payment',
            viz: 'kpi' as const,
            measure: { fn: 'sum' as const, field: 'amount' }, filters: [{ field: 'status', op: 'eq' as const, value: 'paid' }],
          },
        },
        {
          reportId: 'bookings-by-space',
          kind: 'chart' as const,
          name: 'Bookings by space',
          description: 'Which spaces get hired the most, grouped by the linked space.',
          spec: {
            formId: '@pack:booking',
            viz: 'bar' as const,
            joins: [{ via: 'space', formId: '@pack:space', type: 'left' as const }],
            groupBy: { field: '@pack:space::space_name' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'incidents-by-type',
          kind: 'chart' as const,
          name: 'Incidents by type',
          description: 'Incident and damage reports broken down by type.',
          spec: {
            formId: '@pack:incident',
            viz: 'bar' as const,
            groupBy: { field: 'incident_type' },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'venueops-overview',
          kind: 'document' as const,
          name: 'Venue operations overview',
          description: 'A one-page summary of hire activity, revenue and incidents across the venue.',
          blocks: [
            {
              kind: 'text' as const,
              title: 'Venue operations overview',
              body: 'This report summarises hire activity across the venue: how many bookings are on the books, what the venue gets hired for, which spaces earn their keep, the revenue collected, and the incident picture. Use it for committee meetings, owner updates and seasonal planning.',
            },
            { kind: 'report' as const, reportId: 'bookings-total', caption: 'Total bookings taken across the venue.' },
            { kind: 'report' as const, reportId: 'bookings-by-purpose', caption: 'What the venue gets hired for.' },
            { kind: 'report' as const, reportId: 'bookings-by-space', caption: 'Hire counts by space.' },
            { kind: 'report' as const, reportId: 'bookings-over-time', caption: 'Month-by-month booking volume.' },
            { kind: 'report' as const, reportId: 'revenue-total', caption: 'Total payment value recorded.' },
            { kind: 'report' as const, reportId: 'incidents-by-type', caption: 'Incident and damage reports by type.' },
          ],
        },
      ],
    },
  ],
};

export default venueOpsPack;

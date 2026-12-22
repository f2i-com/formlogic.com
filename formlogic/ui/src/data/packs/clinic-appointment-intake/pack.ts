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
  primaryColor: '#0891b2',
  backgroundColor: '#ffffff',
  textColor: '#1f2937',
  fontFamily: 'Inter',
  borderRadius: 'medium',
};

// ── Pack data ───────────────────────────────────────────────────────────────

export const clinicIntakePack: PackData = {
  formatVersion: 1,
  packMeta: {
    id: 'clinic-appointment-intake',
    name: 'Clinic Appointment & Intake',
    description:
      'A light front-desk toolkit for a small clinic: register patients, manage providers, book and track appointments, collect patient intake details and consent, and schedule follow-ups — all linked together on one dashboard. Administrative only; no diagnoses or treatment records.',
    version: '1.0.1',
    author: 'FormLogic',
    tags: ['clinic', 'appointments', 'intake', 'patients', 'front-desk'],
  },

  // ────────────────────────────────────────────────────────────────────────
  // FORMS
  // ────────────────────────────────────────────────────────────────────────
  forms: [
    // ── 1. Patient ────────────────────────────────────────────────────────
    {
      packFormId: 'patient',
      title: 'Patient',
      icon: 'User',
      description:
        'Register a patient with their contact details, date of birth and emergency contact.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'Register a Patient',
          description: 'Capture the patient details so you can book appointments and record intake.',
          required: false,
          properties: {},
        },
        {
          id: 'full_name',
          type: 'short_text',
          label: 'Full Name',
          required: true,
          properties: { placeholder: 'First and last name' },
        },
        {
          id: 'date_of_birth',
          type: 'date',
          label: 'Date of Birth',
          required: true,
          properties: {},
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone Number',
          required: true,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email Address',
          required: false,
          properties: { placeholder: 'you@example.com' },
        },
        {
          id: 'address',
          type: 'long_text',
          label: 'Address',
          required: false,
          properties: { placeholder: 'Street, suburb, state, postcode' },
        },
        {
          id: 'emergency_contact_name',
          type: 'short_text',
          label: 'Emergency Contact Name',
          required: false,
          properties: { placeholder: 'Full name of emergency contact' },
        },
        {
          id: 'emergency_contact_phone',
          type: 'phone',
          label: 'Emergency Contact Phone',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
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
            {
              id: 'k1',
              title: 'Total patients',
              layout: { x: 0, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:patient', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 't1',
              title: 'Patient register',
              layout: { x: 3, y: 0, w: 9, h: 1 },
              kind: 'text',
              text: {
                body: 'Everyone registered at the front desk. Register a patient to book appointments and capture intake.',
              },
            },
            {
              id: 'c1',
              title: 'New patients over time',
              layout: { x: 0, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:patient',
                viz: 'area',
                groupBy: { field: '__submitted_at', bucket: 'month' },
                measure: { fn: 'count' },
                seriesSort: 'label',
                limit: 12,
              },
            },
            {
              id: 'l1',
              title: 'Recent patients',
              layout: { x: 6, y: 1, w: 6, h: 3 },
              kind: 'list',
              list: { formId: '@pack:patient', titleField: 'full_name', subtitleField: 'phone', limit: 6 },
            },
          ],
        },
      },
    },

    // ── 2. Provider ───────────────────────────────────────────────────────
    {
      packFormId: 'provider',
      title: 'Provider',
      icon: 'Stethoscope',
      description:
        'Add a clinician or practitioner with their role and availability status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'full_name',
          type: 'short_text',
          label: 'Provider Name',
          required: true,
          properties: { placeholder: 'e.g. Dr. Alex Morgan' },
        },
        {
          id: 'role',
          type: 'dropdown',
          label: 'Specialty / Role',
          required: true,
          properties: {
            options: [
              { id: 'gp', label: 'General Practitioner', value: 'gp' },
              { id: 'nurse', label: 'Nurse', value: 'nurse' },
              { id: 'physiotherapist', label: 'Physiotherapist', value: 'physiotherapist' },
              { id: 'dentist', label: 'Dentist', value: 'dentist' },
              { id: 'psychologist', label: 'Psychologist', value: 'psychologist' },
              { id: 'specialist', label: 'Specialist', value: 'specialist' },
            ],
          },
        },
        {
          id: 'email',
          type: 'email',
          label: 'Email Address',
          required: false,
          properties: { placeholder: 'provider@clinic.example' },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone Number',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'active',
          type: 'checkboxes',
          label: 'Availability',
          required: false,
          properties: {
            options: [
              { id: 'active', label: 'Currently accepting appointments', value: 'active' },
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
            {
              id: 'k1',
              title: 'Total providers',
              layout: { x: 0, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:provider', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k2',
              title: 'Specialties covered',
              layout: { x: 3, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:provider', viz: 'kpi', measure: { fn: 'countDistinct', field: 'role' } },
            },
            {
              id: 'c1',
              title: 'Specialty share',
              layout: { x: 6, y: 0, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:provider',
                viz: 'donut',
                groupBy: { field: 'role', bucket: 'none' },
                measure: { fn: 'count' },
                limit: 6,
              },
            },
            {
              id: 'c2',
              title: 'Providers added over time',
              layout: { x: 0, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:provider',
                viz: 'area',
                groupBy: { field: '__submitted_at', bucket: 'month' },
                measure: { fn: 'count' },
                seriesSort: 'label',
                limit: 12,
              },
            },
            {
              id: 'l1',
              title: 'Recently added',
              layout: { x: 6, y: 3, w: 6, h: 3 },
              kind: 'list',
              list: { formId: '@pack:provider', titleField: 'full_name', subtitleField: 'role', limit: 6 },
            },
          ],
        },
      },
    },

    // ── 3. Appointment ────────────────────────────────────────────────────
    {
      packFormId: 'appointment',
      title: 'Appointment',
      icon: 'CalendarClock',
      description:
        'Book an appointment for a patient with a provider, including type, date, time and status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'patient',
          type: 'linked_record',
          label: 'Patient',
          required: true,
          properties: { targetFormId: '@pack:patient' },
        },
        {
          id: 'provider',
          type: 'linked_record',
          label: 'Provider',
          required: true,
          properties: { targetFormId: '@pack:provider' },
        },
        {
          id: 'appt_date',
          type: 'date',
          label: 'Appointment Date',
          required: true,
          properties: {},
        },
        {
          id: 'appt_time',
          type: 'time',
          label: 'Appointment Time',
          required: true,
          properties: {},
        },
        {
          id: 'appt_type',
          type: 'dropdown',
          label: 'Appointment Type',
          required: true,
          properties: {
            options: [
              { id: 'new-patient', label: 'New Patient', value: 'new-patient' },
              { id: 'follow-up', label: 'Follow-up', value: 'follow-up' },
              { id: 'consultation', label: 'Consultation', value: 'consultation' },
              { id: 'procedure', label: 'Procedure', value: 'procedure' },
              { id: 'telehealth', label: 'Telehealth', value: 'telehealth' },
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
              { id: 'scheduled', label: 'Scheduled', value: 'scheduled' },
              { id: 'confirmed', label: 'Confirmed', value: 'confirmed' },
              { id: 'arrived', label: 'Arrived', value: 'arrived' },
              { id: 'completed', label: 'Completed', value: 'completed' },
              { id: 'no-show', label: 'No-show', value: 'no-show' },
              { id: 'cancelled', label: 'Cancelled', value: 'cancelled' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Scheduling notes, reason for visit, room…' },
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
            {
              id: 'k1',
              title: 'Total appointments',
              layout: { x: 0, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:appointment', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k2',
              title: 'Patients seen',
              layout: { x: 3, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:appointment', viz: 'kpi', measure: { fn: 'countDistinct', field: 'patient' } },
            },
            {
              id: 'c2',
              title: 'By appointment type',
              layout: { x: 6, y: 0, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:appointment',
                viz: 'donut',
                groupBy: { field: 'appt_type', bucket: 'none' },
                measure: { fn: 'count' },
                limit: 6,
              },
            },
            {
              id: 'c1',
              title: 'By status',
              layout: { x: 0, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:appointment',
                viz: 'bar',
                groupBy: { field: 'status', bucket: 'none' },
                measure: { fn: 'count' },
                seriesSort: 'value',
                sort: 'desc',
                limit: 8,
              },
            },
            {
              id: 'l1',
              title: 'Recent appointments',
              layout: { x: 6, y: 3, w: 6, h: 3 },
              kind: 'list',
              list: { formId: '@pack:appointment', titleField: 'appt_type', subtitleField: 'appt_date', limit: 6 },
            },
            {
              id: 'c3',
              title: 'Booked over time',
              layout: { x: 0, y: 4, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:appointment',
                viz: 'area',
                groupBy: { field: '__submitted_at', bucket: 'month' },
                measure: { fn: 'count' },
                seriesSort: 'label',
                limit: 12,
              },
            },
          ],
        },
      },
    },

    // ── 4. Intake Form ────────────────────────────────────────────────────
    {
      packFormId: 'intake-form',
      title: 'Intake Form',
      icon: 'ClipboardList',
      description:
        'Collect patient intake details before a visit: reason, symptoms, medications and consent.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'patient',
          type: 'linked_record',
          label: 'Patient',
          required: true,
          properties: { targetFormId: '@pack:patient' },
        },
        {
          id: 'reason_for_visit',
          type: 'long_text',
          label: 'Reason for Visit',
          required: true,
          properties: { placeholder: 'Why are you coming in today?' },
        },
        {
          id: 'symptoms',
          type: 'long_text',
          label: 'Current Symptoms',
          required: false,
          properties: { placeholder: 'Describe any symptoms you are experiencing…' },
        },
        {
          id: 'current_medications',
          type: 'long_text',
          label: 'Current Medications',
          required: false,
          properties: { placeholder: 'List any medications you are currently taking…' },
        },
        {
          id: 'preferred_contact',
          type: 'dropdown',
          label: 'Preferred Contact Method',
          required: true,
          properties: {
            options: [
              { id: 'phone', label: 'Phone Call', value: 'phone' },
              { id: 'sms', label: 'Text Message', value: 'sms' },
              { id: 'email', label: 'Email', value: 'email' },
            ],
          },
        },
        {
          id: 'consent',
          type: 'checkboxes',
          label: 'Consent',
          required: true,
          properties: {
            options: [
              { id: 'consent-to-treat', label: 'I consent to be seen and treated by the clinic', value: 'consent-to-treat' },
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
            {
              id: 'k1',
              title: 'Total intakes',
              layout: { x: 0, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:intake-form', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k2',
              title: 'Patients with intake',
              layout: { x: 3, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:intake-form', viz: 'kpi', measure: { fn: 'countDistinct', field: 'patient' } },
            },
            {
              id: 'c1',
              title: 'Preferred contact method',
              layout: { x: 6, y: 0, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:intake-form',
                viz: 'donut',
                groupBy: { field: 'preferred_contact', bucket: 'none' },
                measure: { fn: 'count' },
                limit: 6,
              },
            },
            {
              id: 'c2',
              title: 'Intakes over time',
              layout: { x: 0, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:intake-form',
                viz: 'area',
                groupBy: { field: '__submitted_at', bucket: 'month' },
                measure: { fn: 'count' },
                seriesSort: 'label',
                limit: 12,
              },
            },
            {
              id: 'l1',
              title: 'Recent intakes',
              layout: { x: 6, y: 3, w: 6, h: 3 },
              kind: 'list',
              list: { formId: '@pack:intake-form', titleField: 'reason_for_visit', subtitleField: 'preferred_contact', limit: 6 },
            },
          ],
        },
      },
    },

    // ── 5. Follow-up ──────────────────────────────────────────────────────
    {
      packFormId: 'follow-up',
      title: 'Follow-up',
      icon: 'CalendarPlus',
      description:
        'Schedule a follow-up against an appointment with the next action and its status.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'appointment',
          type: 'linked_record',
          label: 'Appointment',
          required: true,
          properties: { targetFormId: '@pack:appointment' },
        },
        {
          id: 'followup_date',
          type: 'date',
          label: 'Follow-up Date',
          required: true,
          properties: {},
        },
        {
          id: 'action',
          type: 'long_text',
          label: 'Action / Next Steps',
          required: true,
          properties: { placeholder: 'What needs to happen at or before the follow-up…' },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'pending', label: 'Pending', value: 'pending' },
              { id: 'scheduled', label: 'Scheduled', value: 'scheduled' },
              { id: 'completed', label: 'Completed', value: 'completed' },
              { id: 'cancelled', label: 'Cancelled', value: 'cancelled' },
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
            {
              id: 'k1',
              title: 'Total follow-ups',
              layout: { x: 0, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:follow-up', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k2',
              title: 'Appointments covered',
              layout: { x: 3, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:follow-up', viz: 'kpi', measure: { fn: 'countDistinct', field: 'appointment' } },
            },
            {
              id: 'c1',
              title: 'By status',
              layout: { x: 6, y: 0, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:follow-up',
                viz: 'bar',
                groupBy: { field: 'status', bucket: 'none' },
                measure: { fn: 'count' },
                seriesSort: 'value',
                sort: 'desc',
                limit: 6,
              },
            },
            {
              id: 'c2',
              title: 'Scheduled over time',
              layout: { x: 0, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:follow-up',
                viz: 'area',
                groupBy: { field: '__submitted_at', bucket: 'month' },
                measure: { fn: 'count' },
                seriesSort: 'label',
                limit: 12,
              },
            },
            {
              id: 'l1',
              title: 'Recent follow-ups',
              layout: { x: 6, y: 3, w: 6, h: 3 },
              kind: 'list',
              list: { formId: '@pack:follow-up', titleField: 'action', subtitleField: 'status', limit: 6 },
            },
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
      packAppId: 'front-desk',
      name: 'Front Desk',
      description:
        'A front-desk hub for a small clinic: register patients, manage providers, book appointments, capture intake and consent, and schedule follow-ups from one dashboard.',
      settings: { icon: 'Stethoscope' },
      theme: {
        primaryColor: '#0891b2',
        backgroundColor: '#0f172a',
        textColor: '#f8fafc',
        fontFamily: 'Inter',
        borderRadius: 'medium',
      },
      forms: [
        { packFormId: 'patient', displayName: 'Patients', sortOrder: 1, isVisible: true },
        { packFormId: 'provider', displayName: 'Providers', sortOrder: 2, isVisible: true },
        { packFormId: 'appointment', displayName: 'Appointments', sortOrder: 3, isVisible: true },
        { packFormId: 'intake-form', displayName: 'Intake Forms', sortOrder: 4, isVisible: true },
        { packFormId: 'follow-up', displayName: 'Follow-ups', sortOrder: 5, isVisible: true },
      ],
      customScreen: {
        enabled: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            {
              id: 'k1',
              title: 'Patients',
              layout: { x: 0, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:patient', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k2',
              title: 'Providers',
              layout: { x: 3, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:provider', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k3',
              title: 'Appointments',
              layout: { x: 6, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:appointment', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'k4',
              title: 'Follow-ups',
              layout: { x: 9, y: 0, w: 3, h: 1 },
              kind: 'report',
              spec: { formId: '@pack:follow-up', viz: 'kpi', measure: { fn: 'count' } },
            },
            {
              id: 'c1',
              title: 'Appointments by status',
              layout: { x: 0, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:appointment',
                viz: 'bar',
                groupBy: { field: 'status', bucket: 'none' },
                measure: { fn: 'count' },
                seriesSort: 'value',
                sort: 'desc',
                limit: 8,
              },
            },
            {
              id: 'c2',
              title: 'Appointments booked over time',
              layout: { x: 6, y: 1, w: 6, h: 3 },
              kind: 'report',
              spec: {
                formId: '@pack:appointment',
                viz: 'area',
                groupBy: { field: '__submitted_at', bucket: 'month' },
                measure: { fn: 'count' },
                seriesSort: 'label',
                limit: 12,
              },
            },
            {
              id: 'l1',
              title: 'Recent appointments',
              layout: { x: 0, y: 4, w: 8, h: 3 },
              kind: 'list',
              list: { formId: '@pack:appointment', titleField: 'appt_type', subtitleField: 'appt_date', limit: 8 },
            },
            {
              id: 'act1',
              title: 'Recent activity',
              layout: { x: 8, y: 4, w: 4, h: 3 },
              kind: 'activity',
            },
            {
              id: 'a1',
              title: 'Quick actions',
              layout: { x: 0, y: 7, w: 12, h: 1 },
              kind: 'actions',
            },
          ],
        },
      },
      roles: [
        {
          name: 'Clinic Administrator',
          description: 'Full access to all front-desk forms.',
          permissions: [
            { packFormId: 'patient', permission: 'submit_responses' },
            { packFormId: 'patient', permission: 'view_all_responses' },
            { packFormId: 'patient', permission: 'edit_responses' },
            { packFormId: 'patient', permission: 'delete_responses' },
            { packFormId: 'patient', permission: 'export_responses' },
            { packFormId: 'provider', permission: 'submit_responses' },
            { packFormId: 'provider', permission: 'view_all_responses' },
            { packFormId: 'provider', permission: 'edit_responses' },
            { packFormId: 'provider', permission: 'delete_responses' },
            { packFormId: 'provider', permission: 'export_responses' },
            { packFormId: 'appointment', permission: 'submit_responses' },
            { packFormId: 'appointment', permission: 'view_all_responses' },
            { packFormId: 'appointment', permission: 'edit_responses' },
            { packFormId: 'appointment', permission: 'delete_responses' },
            { packFormId: 'appointment', permission: 'export_responses' },
            { packFormId: 'intake-form', permission: 'submit_responses' },
            { packFormId: 'intake-form', permission: 'view_all_responses' },
            { packFormId: 'intake-form', permission: 'edit_responses' },
            { packFormId: 'intake-form', permission: 'delete_responses' },
            { packFormId: 'intake-form', permission: 'export_responses' },
            { packFormId: 'follow-up', permission: 'submit_responses' },
            { packFormId: 'follow-up', permission: 'view_all_responses' },
            { packFormId: 'follow-up', permission: 'edit_responses' },
            { packFormId: 'follow-up', permission: 'delete_responses' },
            { packFormId: 'follow-up', permission: 'export_responses' },
          ],
        },
        {
          name: 'Front Desk',
          description: 'Reception staff who register patients, book appointments and capture intake.',
          permissions: [
            { packFormId: 'patient', permission: 'submit_responses' },
            { packFormId: 'patient', permission: 'view_all_responses' },
            { packFormId: 'patient', permission: 'edit_responses' },
            { packFormId: 'provider', permission: 'view_all_responses' },
            { packFormId: 'appointment', permission: 'submit_responses' },
            { packFormId: 'appointment', permission: 'view_all_responses' },
            { packFormId: 'appointment', permission: 'edit_responses' },
            { packFormId: 'intake-form', permission: 'submit_responses' },
            { packFormId: 'intake-form', permission: 'view_all_responses' },
            { packFormId: 'intake-form', permission: 'edit_responses' },
            { packFormId: 'follow-up', permission: 'submit_responses' },
            { packFormId: 'follow-up', permission: 'view_all_responses' },
          ],
        },
        {
          name: 'Provider',
          description: 'Clinicians who view their patients, appointments and intake, and log follow-ups.',
          permissions: [
            { packFormId: 'provider', permission: 'view_all_responses' },
            { packFormId: 'patient', permission: 'view_all_responses' },
            { packFormId: 'appointment', permission: 'view_all_responses' },
            { packFormId: 'appointment', permission: 'edit_responses' },
            { packFormId: 'intake-form', permission: 'view_all_responses' },
            { packFormId: 'follow-up', permission: 'submit_responses' },
            { packFormId: 'follow-up', permission: 'view_all_responses' },
            { packFormId: 'follow-up', permission: 'edit_responses' },
          ],
        },
      ],
      reports: [
        {
          reportId: 'appt-by-status',
          kind: 'chart',
          name: 'Appointments by status',
          spec: {
            formId: '@pack:appointment',
            viz: 'bar',
            groupBy: { field: 'status' },
            measure: { fn: 'count' },
          },
        },
        {
          reportId: 'appt-over-time',
          kind: 'chart',
          name: 'Appointments booked over time',
          spec: {
            formId: '@pack:appointment',
            viz: 'line',
            groupBy: { field: '__submitted_at', bucket: 'month' },
            measure: { fn: 'count' },
          },
        },
        {
          reportId: 'appt-by-provider-specialty',
          kind: 'chart',
          name: 'Appointments by provider specialty',
          spec: {
            formId: '@pack:appointment',
            viz: 'bar',
            joins: [{ via: 'provider', formId: '@pack:provider', type: 'left' }],
            groupBy: { field: '@pack:provider::role' },
            measure: { fn: 'count' },
          },
        },
        {
          reportId: 'total-patients',
          kind: 'chart',
          name: 'Total patients registered',
          spec: {
            formId: '@pack:patient',
            viz: 'kpi',
            measure: { fn: 'count' },
          },
        },
        {
          reportId: 'front-desk-overview',
          kind: 'document',
          name: 'Front Desk overview',
          description: 'A one-page snapshot of clinic activity, appointment pipeline and patient numbers.',
          blocks: [
            { kind: 'text', title: 'Overview', body: 'A snapshot of appointment pipeline and patient registrations across the front desk.' },
            { kind: 'report', reportId: 'appt-by-status', caption: 'Where each appointment currently sits in the workflow.' },
            { kind: 'report', reportId: 'appt-over-time', caption: 'Monthly booking trend.' },
            { kind: 'report', reportId: 'total-patients' },
          ],
        },
      ],
    },
  ],
};

export default clinicIntakePack;

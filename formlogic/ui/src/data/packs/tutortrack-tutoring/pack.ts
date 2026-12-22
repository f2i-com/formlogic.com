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

export const tutorTrackPack: PackData = {
  formatVersion: 1,
  packMeta: {
    id: 'tutortrack-tutoring',
    name: 'TutorTrack — Tutoring & Lessons Manager',
    description:
      'A tutoring and lessons manager for studios, music teachers, language teachers and coaching centres: keep a student roster and tutor bench, book and track lessons, record progress notes, and bill with invoices — all linked together.',
    version: '1.0.1',
    author: 'FormLogic',
    tags: ['tutoring', 'lessons', 'education', 'students', 'billing'],
  },

  // ────────────────────────────────────────────────────────────────────────
  // FORMS
  // ────────────────────────────────────────────────────────────────────────
  forms: [
    // ── 1. Student ────────────────────────────────────────────────────────
    {
      packFormId: 'student',
      title: 'Student',
      icon: 'Users',
      description:
        'Enrol a student with guardian contacts, their subject or instrument, level and learning goals.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Student',
          description: 'Capture the student and guardian details so lessons, progress and billing stay in one place.',
          required: false,
          properties: {},
        },
        {
          id: 'student_name',
          type: 'short_text',
          label: 'Student Name',
          required: true,
          properties: { placeholder: 'Full name' },
        },
        {
          id: 'guardian_name',
          type: 'short_text',
          label: 'Guardian Name',
          required: false,
          properties: { placeholder: 'Parent or guardian full name' },
        },
        {
          id: 'guardian_email',
          type: 'email',
          label: 'Guardian Email',
          required: false,
          properties: { placeholder: 'guardian@example.com' },
        },
        {
          id: 'phone',
          type: 'phone',
          label: 'Phone Number',
          required: false,
          properties: { placeholder: '(555) 555-5555' },
        },
        {
          id: 'subject',
          type: 'dropdown',
          label: 'Subject or Instrument',
          required: false,
          properties: {
            options: [
              { id: 'mathematics', label: 'Mathematics', value: 'mathematics' },
              { id: 'english', label: 'English', value: 'english' },
              { id: 'science', label: 'Science', value: 'science' },
              { id: 'piano', label: 'Piano', value: 'piano' },
              { id: 'guitar', label: 'Guitar', value: 'guitar' },
              { id: 'violin', label: 'Violin', value: 'violin' },
              { id: 'spanish', label: 'Spanish', value: 'spanish' },
              { id: 'french', label: 'French', value: 'french' },
            ],
          },
        },
        {
          id: 'level',
          type: 'dropdown',
          label: 'Level',
          required: false,
          properties: {
            options: [
              { id: 'beginner', label: 'Beginner', value: 'beginner' },
              { id: 'intermediate', label: 'Intermediate', value: 'intermediate' },
              { id: 'advanced', label: 'Advanced', value: 'advanced' },
              { id: 'exam-preparation', label: 'Exam preparation', value: 'exam-preparation' },
            ],
          },
        },
        {
          id: 'goals',
          type: 'long_text',
          label: 'Learning Goals',
          required: false,
          properties: { placeholder: 'What the student wants to achieve, exam dates, repertoire, focus areas…' },
        },
        {
          id: 'status',
          type: 'dropdown',
          label: 'Status',
          required: true,
          properties: {
            options: [
              { id: 'active', label: 'Active', value: 'active' },
              { id: 'waitlist', label: 'Waitlist', value: 'waitlist' },
              { id: 'paused', label: 'Paused', value: 'paused' },
              { id: 'finished', label: 'Finished', value: 'finished' },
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
            { id: 'k1', title: 'Total students', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:student', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Active', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:student', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'active' }] } },
            { id: 'k3', title: 'Waitlist', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:student', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'waitlist' }] } },
            { id: 'k4', title: 'New this month', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:student', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: '__submitted_at', op: 'this_month' }] } },
            { id: 'c1', title: 'Students by subject', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:student', viz: 'bar', groupBy: { field: 'subject', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'New students over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:student', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c3', title: 'Students by level', layout: { x: 0, y: 4, w: 4, h: 3 }, kind: 'report', spec: { formId: '@pack:student', viz: 'donut', groupBy: { field: 'level', bucket: 'none' }, measure: { fn: 'count' }, limit: 6 } },
            { id: 'l1', title: 'Recent students', layout: { x: 4, y: 4, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:student', titleField: 'student_name', subtitleField: 'subject', limit: 8 } },
          ],
        },
      },
    },

    // ── 2. Tutor ──────────────────────────────────────────────────────────
    {
      packFormId: 'tutor',
      title: 'Tutor',
      icon: 'UserCog',
      description:
        'Add a tutor to the bench with their subjects, weekly availability and hourly rate.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Tutor',
          description: 'Add a tutor with the subjects they teach and the days they can take lessons.',
          required: false,
          properties: {},
        },
        {
          id: 'tutor_name',
          type: 'short_text',
          label: 'Tutor Name',
          required: true,
          properties: { placeholder: 'Full name' },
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
          id: 'subjects',
          type: 'checkboxes',
          label: 'Subjects',
          required: false,
          properties: {
            options: [
              { id: 'mathematics', label: 'Mathematics', value: 'mathematics' },
              { id: 'english', label: 'English', value: 'english' },
              { id: 'science', label: 'Science', value: 'science' },
              { id: 'piano', label: 'Piano', value: 'piano' },
              { id: 'guitar', label: 'Guitar', value: 'guitar' },
              { id: 'violin', label: 'Violin', value: 'violin' },
              { id: 'spanish', label: 'Spanish', value: 'spanish' },
              { id: 'french', label: 'French', value: 'french' },
            ],
          },
        },
        {
          id: 'availability',
          type: 'checkboxes',
          label: 'Availability',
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
          id: 'hourly_rate',
          type: 'number',
          label: 'Hourly Rate ($)',
          required: false,
          properties: { placeholder: '60', min: 0 },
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
            { id: 'k1', title: 'Total tutors', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Active', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'active', op: 'eq', value: 'active' }] } },
            { id: 'k3', title: 'Avg hourly rate', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'kpi', measure: { fn: 'avg', field: 'hourly_rate' } } },
            { id: 'k4', title: 'Added this month', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: '__submitted_at', op: 'this_month' }] } },
            { id: 'c1', title: 'Subjects taught', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'bar', groupBy: { field: 'subjects', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Availability by day', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'bar', groupBy: { field: 'availability', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 7 } },
            { id: 'c3', title: 'Active vs inactive', layout: { x: 0, y: 4, w: 4, h: 3 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'donut', groupBy: { field: 'active', bucket: 'none' }, measure: { fn: 'count' } } },
            { id: 'l1', title: 'The tutor bench', layout: { x: 4, y: 4, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:tutor', titleField: 'tutor_name', subtitleField: 'email', limit: 8 } },
          ],
        },
      },
    },

    // ── 3. Lesson ─────────────────────────────────────────────────────────
    {
      packFormId: 'lesson',
      title: 'Lesson',
      icon: 'CalendarClock',
      description:
        'Book a lesson linking a student and tutor, with date, time, duration, status and fee.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'Book a Lesson',
          description: 'Schedule a lesson and keep its outcome and fee on record.',
          required: false,
          properties: {},
        },
        {
          id: 'student',
          type: 'linked_record',
          label: 'Student',
          required: true,
          properties: { targetFormId: '@pack:student' },
        },
        {
          id: 'tutor',
          type: 'linked_record',
          label: 'Tutor',
          required: true,
          properties: { targetFormId: '@pack:tutor' },
        },
        {
          id: 'lesson_date',
          type: 'date',
          label: 'Lesson Date',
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
          id: 'duration',
          type: 'dropdown',
          label: 'Duration',
          required: false,
          properties: {
            options: [
              { id: '30', label: '30 minutes', value: '30' },
              { id: '45', label: '45 minutes', value: '45' },
              { id: '60', label: '60 minutes', value: '60' },
              { id: '90', label: '90 minutes', value: '90' },
            ],
          },
        },
        {
          id: 'subject',
          type: 'dropdown',
          label: 'Subject',
          required: false,
          properties: {
            options: [
              { id: 'mathematics', label: 'Mathematics', value: 'mathematics' },
              { id: 'english', label: 'English', value: 'english' },
              { id: 'science', label: 'Science', value: 'science' },
              { id: 'piano', label: 'Piano', value: 'piano' },
              { id: 'guitar', label: 'Guitar', value: 'guitar' },
              { id: 'violin', label: 'Violin', value: 'violin' },
              { id: 'spanish', label: 'Spanish', value: 'spanish' },
              { id: 'french', label: 'French', value: 'french' },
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
              { id: 'completed', label: 'Completed', value: 'completed' },
              { id: 'cancelled', label: 'Cancelled', value: 'cancelled' },
              { id: 'no-show', label: 'No-show', value: 'no-show' },
            ],
          },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Lesson Notes',
          required: false,
          properties: { placeholder: 'What was covered, wins, things to revisit next time…' },
        },
        {
          id: 'fee',
          type: 'number',
          label: 'Fee ($)',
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
            { id: 'k1', title: 'Total lessons', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Completed', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'completed' }] } },
            { id: 'k3', title: 'Scheduled', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'scheduled' }] } },
            { id: 'k4', title: 'Fees billed', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'kpi', measure: { fn: 'sum', field: 'fee' }, filters: [{ field: 'status', op: 'eq', value: 'completed' }] } },
            { id: 'c1', title: 'Lessons by subject', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'bar', groupBy: { field: 'subject', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Lessons over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'area', groupBy: { field: 'lesson_date', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c3', title: 'Lessons by status', layout: { x: 0, y: 4, w: 4, h: 3 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' } } },
            { id: 'l1', title: 'Recent lessons', layout: { x: 4, y: 4, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:lesson', titleField: 'subject', subtitleField: 'status', limit: 8 } },
          ],
        },
      },
    },

    // ── 4. Progress Note ──────────────────────────────────────────────────
    {
      packFormId: 'progress-note',
      title: 'Progress Note',
      icon: 'NotebookPen',
      description:
        'Record how a lesson went: the progress area, a score, notes and any homework assigned.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Progress Note',
          description: 'A quick note after a lesson keeps every student’s progress visible term after term.',
          required: false,
          properties: {},
        },
        {
          id: 'student',
          type: 'linked_record',
          label: 'Student',
          required: true,
          properties: { targetFormId: '@pack:student' },
        },
        {
          id: 'lesson',
          type: 'linked_record',
          label: 'Lesson',
          required: true,
          properties: { targetFormId: '@pack:lesson' },
        },
        {
          id: 'area',
          type: 'dropdown',
          label: 'Progress Area',
          required: false,
          properties: {
            options: [
              { id: 'technique', label: 'Technique', value: 'technique' },
              { id: 'theory', label: 'Theory', value: 'theory' },
              { id: 'confidence', label: 'Confidence', value: 'confidence' },
              { id: 'exam-readiness', label: 'Exam readiness', value: 'exam-readiness' },
              { id: 'homework-habits', label: 'Homework habits', value: 'homework-habits' },
            ],
          },
        },
        {
          id: 'score',
          type: 'rating',
          label: 'Score or Confidence',
          required: false,
          properties: { max: 5 },
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'What improved, what needs work, how the student felt…' },
        },
        {
          id: 'homework',
          type: 'long_text',
          label: 'Homework Assigned',
          required: false,
          properties: { placeholder: 'Exercises, pages, pieces or practice minutes for next time…' },
        },
        {
          id: 'follow_up',
          type: 'dropdown',
          label: 'Follow-up Required',
          required: false,
          properties: {
            options: [
              { id: 'yes', label: 'Yes', value: 'yes' },
              { id: 'no', label: 'No', value: 'no' },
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
            { id: 'k1', title: 'Total notes', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Avg score', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'kpi', measure: { fn: 'avg', field: 'score' } } },
            { id: 'k3', title: 'Follow-ups needed', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'follow_up', op: 'eq', value: 'yes' }] } },
            { id: 'k4', title: 'Notes this month', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: '__submitted_at', op: 'this_month' }] } },
            { id: 'c1', title: 'Notes by progress area', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'bar', groupBy: { field: 'area', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Notes over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c3', title: 'Follow-up required', layout: { x: 0, y: 4, w: 4, h: 3 }, kind: 'report', spec: { formId: '@pack:progress-note', viz: 'donut', groupBy: { field: 'follow_up', bucket: 'none' }, measure: { fn: 'count' } } },
            { id: 'l1', title: 'Recent notes', layout: { x: 4, y: 4, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:progress-note', titleField: 'area', subtitleField: 'follow_up', limit: 8 } },
          ],
        },
      },
    },

    // ── 5. Invoice ────────────────────────────────────────────────────────
    {
      packFormId: 'invoice',
      title: 'Invoice',
      icon: 'Receipt',
      description:
        'Raise an invoice for a student covering a billing period, with amount, status and due date.',
      settings: { ...defaultSettings },
      theme: { ...defaultTheme },
      fields: [
        {
          id: 'welcome',
          type: 'welcome_screen',
          label: 'New Invoice',
          description: 'Bill a student for a period of lessons and track it through to paid.',
          required: false,
          properties: {},
        },
        {
          id: 'student',
          type: 'linked_record',
          label: 'Student',
          required: true,
          properties: { targetFormId: '@pack:student' },
        },
        {
          id: 'billing_period',
          type: 'short_text',
          label: 'Billing Period',
          required: false,
          properties: { placeholder: 'e.g. March 2026, Term 2' },
        },
        {
          id: 'amount',
          type: 'number',
          label: 'Amount ($)',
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
              { id: 'paid', label: 'Paid', value: 'paid' },
              { id: 'overdue', label: 'Overdue', value: 'overdue' },
            ],
          },
        },
        {
          id: 'due_date',
          type: 'date',
          label: 'Due Date',
          required: false,
          properties: {},
        },
        {
          id: 'notes',
          type: 'long_text',
          label: 'Notes',
          required: false,
          properties: { placeholder: 'Lesson count, discounts, payment details…' },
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
            { id: 'k1', title: 'Total invoiced', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'sum', field: 'amount' } } },
            { id: 'k2', title: 'Collected', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'eq', value: 'paid' }] } },
            { id: 'k3', title: 'Overdue', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: 'status', op: 'eq', value: 'overdue' }] } },
            { id: 'k4', title: 'Raised this month', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'count' }, filters: [{ field: '__submitted_at', op: 'this_month' }] } },
            { id: 'c1', title: 'Amount by status', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'bar', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'sum', field: 'amount' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'c2', title: 'Invoiced over time', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'area', groupBy: { field: '__submitted_at', bucket: 'month' }, measure: { fn: 'sum', field: 'amount' }, seriesSort: 'label', limit: 12 } },
            { id: 'c3', title: 'Invoices by status', layout: { x: 0, y: 4, w: 4, h: 3 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'donut', groupBy: { field: 'status', bucket: 'none' }, measure: { fn: 'count' } } },
            { id: 'l1', title: 'Recent invoices', layout: { x: 4, y: 4, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:invoice', titleField: 'billing_period', subtitleField: 'status', limit: 8 } },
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
      packAppId: 'tutortrack',
      name: 'TutorTrack',
      description:
        'A tutoring studio hub: manage the student roster and tutor bench, book and track lessons, log progress notes, and stay on top of billing from one dashboard.',
      settings: { icon: 'GraduationCap' },
      theme: {
        primaryColor: '#7c3aed',
        backgroundColor: '#0f172a',
        textColor: '#f8fafc',
        fontFamily: 'Inter',
        borderRadius: 'medium',
      },
      forms: [
        { packFormId: 'student', displayName: 'Students', sortOrder: 1, isVisible: true },
        { packFormId: 'tutor', displayName: 'Tutors', sortOrder: 2, isVisible: true },
        { packFormId: 'lesson', displayName: 'Lessons', sortOrder: 3, isVisible: true },
        { packFormId: 'progress-note', displayName: 'Progress Notes', sortOrder: 4, isVisible: true },
        { packFormId: 'invoice', displayName: 'Invoices', sortOrder: 5, isVisible: true },
      ],
      customScreen: {
        enabled: true,
        kind: 'dashboard',
        dashboard: {
          version: 1,
          cols: 12,
          widgets: [
            { id: 'k1', title: 'Students', layout: { x: 0, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:student', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k2', title: 'Tutors', layout: { x: 3, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:tutor', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k3', title: 'Lessons', layout: { x: 6, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'kpi', measure: { fn: 'count' } } },
            { id: 'k4', title: 'Collected', layout: { x: 9, y: 0, w: 3, h: 1 }, kind: 'report', spec: { formId: '@pack:invoice', viz: 'kpi', measure: { fn: 'sum', field: 'amount' }, filters: [{ field: 'status', op: 'eq', value: 'paid' }] } },
            { id: 'c1', title: 'Lessons over time', layout: { x: 0, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'area', groupBy: { field: 'lesson_date', bucket: 'month' }, measure: { fn: 'count' }, seriesSort: 'label', limit: 12 } },
            { id: 'c2', title: 'Lessons by tutor', layout: { x: 6, y: 1, w: 6, h: 3 }, kind: 'report', spec: { formId: '@pack:lesson', viz: 'bar', joins: [{ via: 'tutor', formId: '@pack:tutor', type: 'left' }], groupBy: { field: '@pack:tutor::tutor_name', bucket: 'none' }, measure: { fn: 'count' }, seriesSort: 'value', sort: 'desc', limit: 8 } },
            { id: 'a1', title: 'Quick actions', layout: { x: 0, y: 4, w: 12, h: 1 }, kind: 'actions' },
            { id: 'l1', title: 'Recent lessons', layout: { x: 0, y: 5, w: 8, h: 3 }, kind: 'list', list: { formId: '@pack:lesson', titleField: 'subject', subtitleField: 'status', limit: 8 } },
            { id: 'v1', title: 'Recent activity', layout: { x: 8, y: 5, w: 4, h: 3 }, kind: 'activity' },
          ],
        },
      },
      roles: [
        {
          name: 'Studio Owner',
          description: 'Full access to every TutorTrack form.',
          permissions: [
            { packFormId: 'student', permission: 'submit_responses' },
            { packFormId: 'student', permission: 'view_all_responses' },
            { packFormId: 'student', permission: 'edit_responses' },
            { packFormId: 'student', permission: 'delete_responses' },
            { packFormId: 'student', permission: 'export_responses' },
            { packFormId: 'tutor', permission: 'submit_responses' },
            { packFormId: 'tutor', permission: 'view_all_responses' },
            { packFormId: 'tutor', permission: 'edit_responses' },
            { packFormId: 'tutor', permission: 'delete_responses' },
            { packFormId: 'tutor', permission: 'export_responses' },
            { packFormId: 'lesson', permission: 'submit_responses' },
            { packFormId: 'lesson', permission: 'view_all_responses' },
            { packFormId: 'lesson', permission: 'edit_responses' },
            { packFormId: 'lesson', permission: 'delete_responses' },
            { packFormId: 'lesson', permission: 'export_responses' },
            { packFormId: 'progress-note', permission: 'submit_responses' },
            { packFormId: 'progress-note', permission: 'view_all_responses' },
            { packFormId: 'progress-note', permission: 'edit_responses' },
            { packFormId: 'progress-note', permission: 'delete_responses' },
            { packFormId: 'progress-note', permission: 'export_responses' },
            { packFormId: 'invoice', permission: 'submit_responses' },
            { packFormId: 'invoice', permission: 'view_all_responses' },
            { packFormId: 'invoice', permission: 'edit_responses' },
            { packFormId: 'invoice', permission: 'delete_responses' },
            { packFormId: 'invoice', permission: 'export_responses' },
          ],
        },
        {
          name: 'Studio Coordinator',
          description: 'Front-desk staff who enrol students, book lessons and manage billing.',
          permissions: [
            { packFormId: 'student', permission: 'submit_responses' },
            { packFormId: 'student', permission: 'view_all_responses' },
            { packFormId: 'student', permission: 'edit_responses' },
            { packFormId: 'tutor', permission: 'view_all_responses' },
            { packFormId: 'lesson', permission: 'submit_responses' },
            { packFormId: 'lesson', permission: 'view_all_responses' },
            { packFormId: 'lesson', permission: 'edit_responses' },
            { packFormId: 'progress-note', permission: 'view_all_responses' },
            { packFormId: 'invoice', permission: 'submit_responses' },
            { packFormId: 'invoice', permission: 'view_all_responses' },
            { packFormId: 'invoice', permission: 'edit_responses' },
          ],
        },
        {
          name: 'Tutor',
          description: 'Tutors who see their students and lessons, update outcomes and log progress notes.',
          permissions: [
            { packFormId: 'tutor', permission: 'view_all_responses' },
            { packFormId: 'student', permission: 'view_all_responses' },
            { packFormId: 'lesson', permission: 'view_all_responses' },
            { packFormId: 'lesson', permission: 'edit_responses' },
            { packFormId: 'progress-note', permission: 'submit_responses' },
            { packFormId: 'progress-note', permission: 'view_all_responses' },
            { packFormId: 'progress-note', permission: 'edit_responses' },
          ],
        },
      ],
      reports: [
        {
          reportId: 'lessons-total',
          kind: 'chart' as const,
          name: 'Total lessons',
          description: 'Count of every lesson booked across the studio.',
          spec: {
            formId: '@pack:lesson',
            viz: 'kpi' as const,
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'lessons-by-status',
          kind: 'chart' as const,
          name: 'Lessons by status',
          description: 'Count of lessons broken down by their current status.',
          spec: {
            formId: '@pack:lesson',
            viz: 'bar' as const,
            groupBy: { field: 'status' },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'lessons-over-time',
          kind: 'chart' as const,
          name: 'Lessons over time',
          description: 'Monthly trend of lessons booked.',
          spec: {
            formId: '@pack:lesson',
            viz: 'line' as const,
            groupBy: { field: '__submitted_at', bucket: 'month' as const },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'lesson-revenue',
          kind: 'chart' as const,
          name: 'Lesson revenue',
          description: 'Total fees for completed lessons.',
          spec: {
            formId: '@pack:lesson',
            viz: 'kpi' as const,
            measure: { fn: 'sum' as const, field: 'fee' }, filters: [{ field: 'status', op: 'eq' as const, value: 'completed' }],
          },
        },
        {
          reportId: 'lessons-by-tutor',
          kind: 'chart' as const,
          name: 'Lessons by tutor',
          description: 'Lesson counts grouped by the linked tutor.',
          spec: {
            formId: '@pack:lesson',
            viz: 'bar' as const,
            joins: [{ via: 'tutor', formId: '@pack:tutor', type: 'left' as const }],
            groupBy: { field: '@pack:tutor::tutor_name' },
            measure: { fn: 'count' as const },
            seriesSort: 'value' as const,
            sort: 'desc' as const,
          },
        },
        {
          reportId: 'invoices-by-status',
          kind: 'chart' as const,
          name: 'Invoices by status',
          description: 'Count of invoices broken down by billing status.',
          spec: {
            formId: '@pack:invoice',
            viz: 'bar' as const,
            groupBy: { field: 'status' },
            measure: { fn: 'count' as const },
          },
        },
        {
          reportId: 'tutortrack-overview',
          kind: 'document' as const,
          name: 'Tutoring studio overview',
          description: 'High-level summary of lesson activity, tutor workload and billing.',
          blocks: [
            {
              kind: 'text' as const,
              title: 'Tutoring studio overview',
              body: 'This report summarises lesson activity, tutor workload and billing across the studio. Use it to monitor how many lessons are being taught, which tutors carry the load, how revenue is tracking, and where invoices sit in the billing cycle.',
            },
            { kind: 'report' as const, reportId: 'lessons-total', caption: 'Every lesson booked across the studio.' },
            { kind: 'report' as const, reportId: 'lessons-by-status', caption: 'Lesson counts by current status.' },
            { kind: 'report' as const, reportId: 'lessons-over-time', caption: 'Month-by-month lesson volume.' },
            { kind: 'report' as const, reportId: 'lessons-by-tutor', caption: 'Teaching load by tutor.' },
            { kind: 'report' as const, reportId: 'lesson-revenue', caption: 'Total lesson fees to date.' },
            { kind: 'report' as const, reportId: 'invoices-by-status', caption: 'Where invoices sit in the billing cycle.' },
          ],
        },
      ],
    },
  ],
};

export default tutorTrackPack;

import type { GuideRouteSection } from './formlogicAiml';

type Stop = readonly [target: string, narration: string];

// bot.computer resolves a target by data-bot-showcase or id, skipping missing,
// hidden and inert elements. Keep alternatives for mobile, conditional panels,
// demo workspaces and server features here without reading the visitor's data.
const navigation: Stop = ['sidebar-nav', 'Use the workspace shortcuts to return home or switch between apps and forms.'];
const appSections: Stop = ['app-sections', 'These shortcuts belong to the current app. Choose a section to work on it.'];
const suiteBuilder: Stop[] = [
  ['suite-workflow', 'Start with the selected workflow. Choose Customise to compare other ways of working or add an extension.'],
  ['suite-apps', 'Check which apps the workflow needs. Changing your selection also changes the connections below.'],
  ['suite-connections', 'Check what moves between apps and in which direction. Installing the apps gives them no access to each other’s records.'],
  ['suite-target', 'This panel shows whether installation is available. When it is, sign in and check your business and site before confirming.'],
];

function stops(section: GuideRouteSection, pathname: string): Stop[] {
  switch (section) {
    case 'landing': return [
      ['hero', '[wave] Welcome to FormLogic! Choose Browse apps to find a starting point for bookings, orders or everyday tasks.'],
      ['aokie-demo', 'Play the Salon Studio call or read the transcript. Listen for the haircut request that goes to the team for review.'],
      ['platform', 'Choose a workspace preview. Follow a form from the builder to Responses, then explore Analytics and Automations.'],
      ['aokie', 'Try Rooms, Equipment or Food. Compare a booking that needs caller confirmation with a food order sent for staff review.'],
      ['preview', 'Add a job note in Field Ops, then switch to the shared table and charts to see what changed.'],
      ['live-demo', 'Explore an example or browse the marketplace to find an app for your trade.'],
      ['form-examples', 'Open a public form to see what your customers would fill in. Use sample details.'],
      ['portable-apps', 'Have a project already? Upload a SoftN app, connect an external service or build forms and dashboards from your tables.'],
      ['desktop', 'OAIY Desktop is optional. It lets FormLogic use local models and compatible hardware, including a phone for Aokie.'],
      ['pricing', '[smile] Start with a free workspace. You can use the visual tools on their own or connect your preferred AI later.'],
    ];
    case 'industries': return /^\/industries\/[^/]/.test(pathname) ? [
      ['industry-workflow', 'Check the tasks this industry guide covers. Choose Try to open a temporary preview or Install options to see the listing.'],
      ['industry-apps', 'Compare the jobs each app handles. Open a title for details about that app.'],
      ['industry-faq', 'Before you install, review the answers about sign-in, record sharing and optional phone reception.'],
    ] : [
      ['industry-list', 'Choose an industry to see the work its apps cover and try a sample workflow.'],
      ['industry-browse', 'Need a different starting point? Browse all apps to search by trade, task or tag.'],
    ];
    case 'suites': return /^\/suites\/[^/]/.test(pathname) ? suiteBuilder : [
      ['suite-list', 'Reopen one of your suites or check an installation in progress.'],
      ['suite-search', 'Find a business suite by industry, task or app. Try searching for salon.'],
      ['suite-options', 'Each card shows the apps and connections in a starting workflow. Open a card to explore it before installing.'],
    ];
    case 'suite-setup':
      if (pathname.startsWith('/suite-handoffs/')) return [
        ['suite-handoff', 'Check the request against the original evidence. Recording a review does not carry out the transaction.'],
      ];
      if (pathname.startsWith('/apps/')) return [
        ['suite-independent', 'Use your own assigned account. Check the records independently before deciding whether to approve this request.'],
      ];
      if (pathname.startsWith('/suite-jobs/')) return [
        ['suite-progress', 'Check the completed steps and the current status. You can leave this page and reopen the job from installation history.'],
        ['suite-nav', 'Return to all suites or check earlier installation activity here.'],
      ];
      return [
        ['suite-list', 'Open a suite to see its dashboard. Choose an installation activity to check its progress.'],
        ['suite-business', 'Check the business, site and current status. Review connections to see what still needs your permission.'],
        ['suite-installed-apps', 'Open a listed app to start work. Check the individual app status if it is unavailable.'],
        ['suite-manage', 'Check previous changes and preview any available updates or repairs before confirming.'],
        ['suite-aokie', 'Check which apps can use an optional receptionist. Each one needs separate setup and approval.'],
        ['suite-permissions', 'Check each direction, the records, fields and expiry. Grant only the access you intend. Transactions may still need independent review.'],
        ['suite-setup-step', 'Verify the original records and who needs access. Review any evidence, scope and expiry before approving.'],
        ...suiteBuilder,
        ['suite-nav', 'Return to the suite catalogue or reopen an installation from its history.'],
      ];
    case 'marketplace': return /^\/packs\/[^/]/.test(pathname) ? [
      ['pack-overview', 'Check the publisher and listing details. If a preview is available, try the workflow with sample data.'],
      ['install-app', 'Check the available installation options for this listing and sign in if prompted.'],
      ['pack-install-review', 'Review the destination and requested permissions before you confirm.'],
    ] : [
      ['marketplace-sections', 'Choose Browse to find apps. Your other marketplace sections are available here.'],
      ['marketplace-catalog', 'Search by trade, task or tag. Try hairdressing, then narrow the results with the filters.'],
      ['marketplace-layout', 'Switch between grid and list views. Open a result to see its details and available previews.'],
    ];
    case 'dashboard': return [
      ['demo-nav', 'Switch between the App catalogue and Installed examples to explore the demo workspace.'],
      ['demo-search', 'Try searching for hairdressing to find Salon Studio. Use the filters to narrow your results.'],
      ['demo-apps', 'Choose Try on an app to open a private copy with temporary data. Choose Details for its marketplace listing.'],
      ['dashboard-quick-search', 'Search your forms by name. Open a match to work with its records, edit the form or check analytics.'],
      ['home-start', 'Pick a starting task to create something in your workspace.'],
      ['home-apps', 'Open one of your apps here or go to Apps for the full list.'],
      navigation,
    ];
    case 'aokie': return [
      ['how-it-works', 'Follow a call from your phone through OAIY Desktop to FormLogic. Aokie is an optional receptionist.'],
      ['requirements', 'Check Windows, Bluetooth adapter and model requirements before pairing your phone.'],
      ['setup', 'Follow these steps to connect the phone, choose when to answer and test the setup.'],
      ['troubleshooting', 'If a test call fails, match the symptom to the checks in this section.'],
      ['privacy', 'Review how your setup handles call audio and which details reach FormLogic.'],
    ];
    case 'ai-setup': return pathname.startsWith('/connect-ai') ? [
      ['ai-progress', 'Choose how to connect your AI, check the connection and see where to use it. You can also skip setup.'],
      ['ai-step', 'Follow the current step yourself. Keep your sign-in details and keys out of chat.'],
    ] : [
      ['ai-workspace', 'Sign in or create a workspace first. Complete any account checks yourself.'],
      ['ai-connect', 'Open AI setup for OAIY or another provider. For an external client, copy the MCP address and review its access.'],
      ['ai-request', 'Describe the app you need. Include who will use it, what they should see and which actions need approval.'],
    ];
    case 'apps': return /^\/apps\/new\/?$/.test(pathname) ? [
      ['app-methods', 'Choose Web app for a starter project, Forms to collect data, or Upload for an existing project.'],
      ['create-method-title', 'Follow the instructions for the method you selected. You can switch methods before creating the app.'],
    ] : [
      ['apps-toolbar', 'Find an app by name, address or template. Filter the list or switch views here.'],
      ['create-app', 'Choose Create app for a web starter, a forms app or an upload.'],
      appSections, navigation,
    ];
    case 'app-settings': return [
      ['app-settings-tabs', 'Choose Appearance for branding, or open the section that controls access to the app.'],
      ['app-logo', 'Enter the address of your logo here if you want to use one.'],
      ['app-icon-picker', 'Choose an icon and check the preview of your app tile.'],
      ['app-accent', 'Pick an accent colour or enter a colour code to match your business.'],
      appSections, navigation,
    ];
    case 'app-studio': return [
      ['studio-nav', 'Check the current section and publishing status. Review changes before making them available to users.'],
      appSections, navigation,
    ];
    case 'softn-workspace': return [
      ['web-status', 'Check the app version and whether the app is live or still a draft.'],
      ['web-preview', 'Try the app in the preview before publishing changes. Use sample details when testing.'],
      ['web-data', 'Check how this app stores data and which tools are available for its current setup.'],
      appSections, navigation,
    ];
    case 'forms': return [
      ['forms-search', 'Search forms and apps by name, change the sort order or switch views.'],
      ['forms-filter', 'Filter the results by status. Open a form title to edit it or select its response count to review entries.'],
      navigation,
    ];
    case 'form-builder': return [
      ['builder-header', 'Name your form and check the save status here.'],
      ['builder-palette', 'Choose a field to add a question. Try a short text field for a name.'],
      ['builder-canvas', 'Arrange questions in the order you want people to answer them. Select a question to edit it.'],
      ['builder-properties', 'Set the question label and any validation rules for the selected field.'],
      ['builder-toolbar', 'Preview the form and test the questions before publishing or sharing it.'],
    ];
    case 'responses': return [
      ['responses-search', 'Search answers to find a submission. Unlock your vault first if the form is private.'],
      ['responses-dates', 'Narrow the results by date, then open a record to review the details.'],
      ['related-responses', 'Move between records from the same list with the previous and next controls.'],
      ['analytics-range', 'Choose a chart range to compare response counts. Use the table to open the records for a day.'],
      navigation,
    ];
    case 'flows': return pathname.startsWith('/diagrams') ? [
      ['diagram-start', 'Start a new diagram to sketch how your system should work.'],
      ['diagram-search', 'Search for a saved diagram to keep working on it.'],
      ['diagram-timeline', 'Open the build timeline to check progress on this diagram.'],
      navigation,
    ] : [
      ['flows-nav', 'Choose Create a flow to start an automation or Existing flows to work on a saved one.'],
      ['flows-canvas', 'Start from a template or open a flow. Check what starts it and which actions run before enabling it.'],
      navigation,
    ];
    case 'settings': return [
      ['settings-sections', 'Choose the settings section you want to change.'],
      ['settings-search', 'Search for a setting by name to jump to its panel.'],
      ['settings-guide', 'Choose your guide and turn spoken answers on or off here.'],
    ];
    case 'docs': return [
      ['docs-menu-toggle', 'Use Search docs to open the list of guides on a small screen.'],
      ['docs-toc', 'Search the guide titles or choose a topic from the list.'],
      ['docs-content', 'Read the selected guide here. Follow its links for related steps.'],
    ];
    case 'db-import': return [
      ['db-import-steps', 'Check the steps for connecting a database, mapping tables, generating forms and importing rows.'],
      ['db-import-workspace', 'Follow the current step here. Review the tables and field mappings before importing any records.'],
    ];
    case 'workspace': return [appSections, navigation, ['create-app', 'Create an app here when you are ready to start a new project.']];
  }
}

export function tourStopsForSection(section: GuideRouteSection, pathname: string): string {
  return stops(section, pathname).map(([target, text]) =>
    `<stop target="${target}">${text.replaceAll('&', '&amp;').replaceAll('<', '&lt;')}</stop>`
  ).join('\n');
}

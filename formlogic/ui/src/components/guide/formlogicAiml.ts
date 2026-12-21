/**
 * Route-aware AIML 2.0 knowledge base for FormLogic's optional bot.computer interactive guide.
 *
 * Uses bot.computer's native `<tour><stop target="...">`, `<showcase target="...">`,
 * `<chips>`, `<reply>`, `<srai>`, and gesture tags (`[wave]`, `[nod]`, `[smile]`,
 * `[thumbsup]` and `[cheerful]`) for contextual help and spoken walkthroughs.
 */

import { tourStopsForSection } from './formlogicTour';

export type GuideRouteSection =
  | 'industries'
  | 'suites'
  | 'suite-setup'
  | 'aokie'
  | 'ai-setup'
  | 'landing'
  | 'marketplace'
  | 'dashboard'
  | 'apps'
  | 'app-settings'
  | 'app-studio'
  | 'softn-workspace'
  | 'form-builder'
  | 'responses'
  | 'forms'
  | 'flows'
  | 'settings'
  | 'docs'
  | 'db-import'
  | 'workspace';

export interface FormLogicGuideContext {
  section: GuideRouteSection;
  greeting: string;
  aimlXml: string;
  facts: Record<string, string>;
}

export function classifyGuideRoute(pathname: string, signedIn: boolean): GuideRouteSection {
  if (pathname === '/' && !signedIn) return 'landing';
  if (pathname.startsWith('/packs')) return 'marketplace';
  if (/^\/industries(?:\/|$)/.test(pathname)) return 'industries';
  if (/^\/suites(?:\/|$)/.test(pathname)) return 'suites';
  if (/^\/suite-(?:jobs|installations|handoffs)(?:\/|$)/.test(pathname) || /^\/apps\/[^/]+\/review\//.test(pathname)) return 'suite-setup';
  if (pathname.startsWith('/aokie')) return 'aokie';
  if (pathname.startsWith('/ai-setup') || pathname.startsWith('/connect-ai')) return 'ai-setup';
  if (pathname.startsWith('/docs')) return 'docs';
  if (pathname === '/dashboard' || (pathname === '/' && signedIn)) return 'dashboard';
  if (/^\/apps\/[^/]+\/settings/.test(pathname)) return 'app-settings';
  if (/^\/apps\/[^/]+\/studio/.test(pathname)) return 'app-studio';
  if (/^\/apps\/[^/]+\/web/.test(pathname)) return 'softn-workspace';
  if (pathname.startsWith('/apps')) return 'apps';
  if (pathname.startsWith('/builder') || pathname.startsWith('/admin/builder')) return 'form-builder';
  if (pathname.startsWith('/responses') || pathname.startsWith('/analytics')) return 'responses';
  if (pathname.startsWith('/forms')) return 'forms';
  if (pathname.startsWith('/import')) return 'db-import';
  if (pathname.startsWith('/flows') || pathname.startsWith('/diagrams')) return 'flows';
  if (pathname.startsWith('/settings')) return 'settings';
  return 'workspace';
}

export { isGuideHiddenPath } from './guideVisibility';

// The signed-in dashboard is at /. The shared demo keeps the marketing site
// at / and opens its catalogue at /dashboard.
function pagePrompts(section: GuideRouteSection, signedIn: boolean, botName: string) {
  const tour = 'Take me on a tour';
  const demos = 'Show me the live demos';
  const sandbox = 'How does the sandbox work?';
  const search = 'How do I find an app?';
  const brand = 'Can I change the colours and logo?';
  const suites = 'What is a business suite?';
  const approval = 'Who approves connections?';
  const aokie = 'How do I set up Aokie?';
  const ai = 'How do I connect my AI?';
  const studio = 'How do I build an app in Studio?';
  const form = 'How do I build a form?';
  const records = 'How do linked records work?';
  const flows = 'What can Flows automate?';
  const tables = 'How do forms and apps connect?';
  const menus: Record<GuideRouteSection, [string, string, string, string]> = {
    landing: ["I can show you around, help you find an app or explain the salon call.", search, 'Play the Aokie demo', demos],
    industries: ['Choose a trade, then try a task with sample data.', search, suites, sandbox],
    marketplace: ['Search by trade or task. You can try a preview before you install.', search, sandbox, 'How do I install an app?'],
    suites: ['Explore a business suite to see which apps work together and what they can share.', suites, 'Can I install a suite?', approval],
    'suite-setup': ['I can explain installation history, connection permissions and requests for review.', 'Where is installation history?', approval, 'Who reviews requests?'],
    aokie: ['I can walk you through Aokie phone setup and explain which calls need review.', aokie, 'Can Aokie book a room?', 'Can Aokie take food orders?'],
    'ai-setup': ['I can help you connect your AI and check what it can access.', ai, 'How do API keys and MCP work?', 'What is OAIY Desktop?'],
    dashboard: signedIn
      ? ['You’re on Home. Ask me how to find your apps, create a form or automate a task.', 'Where are my apps?', form, flows]
      : ['Welcome to the demo. Try searching for hairdressing, then open Salon Studio.', search, sandbox, brand],
    apps: ['Open an existing app, start a new one or browse the Marketplace.', studio, 'How do I install an app?', brand],
    'app-settings': ['I can help with the look of your app, navigation and access.', 'How do I customise my app icon and theme?', 'How do roles and custom domains work?', 'How do menu links work?'],
    'app-studio': ['Welcome to App Studio. I can guide you from the first screen to publication.', studio, 'How do custom screens work?', 'How do I publish my app?'],
    'softn-workspace': ['This is your SoftN workspace. Ask about app design, connected forms or the optional receptionist.', brand, tables, aokie],
    'form-builder': ['Welcome to the Form Builder. Ask about adding questions, showing fields or publishing.', 'What field types exist?', 'How does conditional logic work?', 'How do I publish a form?'],
    forms: ['I can help you create a form or connect it to your records.', form, records, tables],
    responses: ['I can explain how to find a submission, check a chart or export results.', 'How do I find responses?', 'How do charts work?', 'How do I export data?'],
    flows: ['I can show you how a trigger starts a flow or help you sketch it in Diagrams.', flows, 'How do Diagrams work?', 'What is Aokie?'],
    settings: ['Search Settings for Interactive guide to change my voice or appearance.', 'How do I change your voice?', 'How do backups work?', ai],
    docs: ['Search the docs or ask me how to get started.', form, 'How do I import an existing database?', 'Can I self-host FormLogic?'],
    'db-import': ['I can explain how to import tables and check links between them.', 'How do I import an existing database?', 'What is a local bridge?', records],
    workspace: ['I can help you find an app or get started with FormLogic.', search, form, 'What can you teach me?'],
  };
  const [intro, ...topics] = menus[section];
  return { greeting: `[wave] Hi, I'm ${botName}. ${intro}`, chips: [tour, ...topics] };
}

/**
 * Sanitizes user-supplied custom AIML so it cannot break the surrounding `<aiml>` wrapper.
 * If the user pastes a full `<aiml>...</aiml>` document, extracts its inner `<category>` blocks.
 */
function extractCustomCategories(raw: string | undefined): string {
  const trimmed = (raw ?? '').trim();
  if (!trimmed) return '';
  const inner = trimmed
    .replace(/^<\?xml[\s\S]*?\?>\s*/i, '')
    .replace(/^<aiml\b[^>]*>/i, '')
    .replace(/<\/aiml>\s*$/i, '')
    .trim();
  if (/<script\b/i.test(inner)) return '';
  return inner;
}

function escapeXmlText(value: string): string {
  return value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

export function buildFormLogicGuideContext(
  pathname: string,
  signedIn: boolean,
  botName: string,
  customAiml?: string,
): FormLogicGuideContext {
  const section = classifyGuideRoute(pathname, signedIn);
  const { greeting, chips } = pagePrompts(section, signedIn, botName);
  const tourStops = tourStopsForSection(section, pathname);
  // A question can be asked on any page. Never direct the guide to a
  // spotlight that belongs to a different page.
  function focus(...targets: string[]) {
    const target = targets.find(name => {
      if (signedIn && name.startsWith('demo-')) return false;
      return tourStops.includes(`target="${name}"`);
    });
    return target ? `<showcase target="${target}"/>` : '';
  }
  const extraCategories = extractCustomCategories(customAiml);

  const chipXml = chips
    .map((c) => `    <chip>${escapeXmlText(c)}</chip>`)
    .join('\n');

  const aimlXml = `<aiml version="2.0">
  <chips>
${chipXml}
  </chips>

  <!-- 1. Guided tour and product overview -->
  <category>
    <pattern>TAKE ME ON A TOUR | GIVE ME A TOUR | SHOW ME AROUND | TOUR | TOUR THIS PAGE | WALKTHROUGH | GUIDE ME | START TOUR</pattern>
    <template>
      <tour>
${tourStops}
      </tour>
    </template>
  </category>

  <category>
    <pattern># WHAT CAN YOU TEACH ME # | # WHAT CAN I DO ON THIS PAGE # | # WHAT CAN YOU DO # | # TOPICS # | # HELP # | # WHAT DO YOU KNOW # | # HELLO # | # HI # | # GET STARTED #</pattern>
    <template>
      [wave] I can walk you through this page, show you a sample workspace or help you choose an app. Try asking how a phone order reaches your team.
      <reply>Take me on a tour</reply>
      <reply>How do I find an app?</reply>
      <reply>Show me Field Ops</reply>
      <reply>Can Aokie take food orders?</reply>
    </template>
  </category>

  <category>
    <pattern># WHAT IS FORMLOGIC # | # FORM LOGIC # | # HOW DOES THIS WORK # | # HOW DOES THIS ALL WORK # | # HOW DOES FORMLOGIC WORK # | # EXPLAIN FORMLOGIC # | # ABOUT FORMLOGIC # | # OVERVIEW #</pattern>
    <template>
      ${focus('hero')}[smile] FormLogic helps you manage bookings, orders and everyday work. Start with a ready-made app or build your own forms. You can track responses, spot trends and automate follow-up.
      <reply>How do I find an app?</reply>
      <reply>Show me the live demos</reply>
      <reply>What can Flows automate?</reply>
    </template>
  </category>

  <category>
    <pattern># PRODUCT # | # INSIDE FORMLOGIC # | # HOW IT WORKS # | # PRODUCT TOUR #</pattern>
    <template>
      ${focus('platform')}[nod] In the Product section, switch between Form builder, Responses, Analytics and Automations. Open a picture for a closer look or follow the guide for that task.
      <reply>Show me Field Ops</reply>
      <reply>How do I build a form?</reply>
      <reply>What can Flows automate?</reply>
    </template>
  </category>

  <category>
    <pattern># FIELD OPS # | # JOB NOTE # | # SAMPLE WORKSPACE # | # SHARED TABLE #</pattern>
    <template>
      ${focus('preview')}[smile] On the homepage, open Field Ops. Add an urgent job note in App, find it in Shared SQLite, then check the urgent count in Charts and API. This sample resets when you reload.
      <reply>How do forms and apps connect?</reply>
      <reply>Show me the live demos</reply>
    </template>
  </category>

  <category>
    <pattern># SOFTN # | # SHARED SQLITE # | # SQLITE # | # WORK TOGETHER # | # SQLITE BINDING # | # SQLITE BINDINGS # | # TABLE BINDING #</pattern>
    <template>
      ${focus('portable-apps')}[nod] SoftN apps can have their own screens and database. Connect a form to a compatible table to use the same records in both views. For example, a job note can feed a chart without being entered twice.
      <reply>Show me Field Ops</reply>
      <reply>Which backend languages are supported?</reply>
      <reply>How do linked records work?</reply>
    </template>
  </category>

  <category>
    <pattern># BACKEND LANGUAGE # | # BACKEND LANGUAGES # | # PHP # | # RUST # | # PYTHON # | # NODE # | # JAVASCRIPT # | # PORTABLE APP # | # PORTABLE APPS # | # BUILD APPS # | # AI STUDIO #</pattern>
    <template>
      ${focus('portable-apps', 'create-app')}[nod] Start with a template in the visual builder or upload a SoftN project. FormLogic supports PHP, Rust, JavaScript and Python backends where the host provides the runtime.
      <reply>How do I build an app in Studio?</reply>
      <reply>How do forms and apps connect?</reply>
      <reply>How do external API keys work?</reply>
    </template>
  </category>

  <!-- 2. Finding, trying and installing an app -->
  <category>
    <pattern># HOW MANY APPS # | # APP COUNT # | # NUMBER OF APPS #</pattern>
    <template>
      ${focus('hero', 'marketplace-catalog', 'demo-search')}[nod] Open the Marketplace and clear your search and filters to see the current catalogue count. The apps available depend on the site you use.
      <reply>How do I find an app?</reply>
      <reply>Show me the live demos</reply>
    </template>
  </category>

  <category>
    <pattern># FIND AN APP # | # PICK THE RIGHT APP # | # RIGHT APP # | # PICK AN APP # | # BUSINESS SECTOR # | # CHOOSE AN APP # | # CHOOSE YOUR APP # | # BROWSE APPS # | # SEE THE APPS # | # BUSINESS APPS # | # SEARCH APPS # | # SEARCH FOR AN APP # | # HAIRDRESSING # | # SALON STUDIO # | # INDUSTRY # | # INDUSTRIES # | # TAGS # | # TRADE # | # CATALOGUE # | # CATALOG # | # MARKETPLACE # | # APPS FOR MY BUSINESS #</pattern>
    <template>
      ${focus('demo-search', 'marketplace-catalog', 'industry-list', 'industry-apps', 'hero', 'home-apps')}[smile] ${section === 'dashboard' && !signedIn
        ? 'In App catalogue, type hairdressing into Search apps. Choose Try app on Salon Studio, or select a tag to find similar apps. Installed examples opens the shared workspace.'
        : 'Search the Marketplace by trade or task. Try hairdressing to find Salon Studio. You can also choose Browse by industry on the homepage to see examples for your business.'}
      <reply>How does the sandbox work?</reply>
      <reply>How do I install an app?</reply>
      <reply>What is a business suite?</reply>
    </template>
  </category>

  <category>
    <pattern># DEMO # | # DEMOS # | # LIVE DEMO # | # LIVE DEMOS # | # TRY DEMO # | # TRY LIVE DEMO # | # DEMO APPS # | # TRY THE BUSINESS APPS # | # WITHOUT AN ACCOUNT # | # WITHOUT SIGNING IN # | # WITHOUT SIGNUP # | # DEMO DASHBOARD # | # WHERE IS THE DEMO # | # APP CATALOGUE # | # INSTALLED EXAMPLES #</pattern>
    <template>
      ${focus('demo-apps', 'live-demo', 'marketplace-catalog')}[thumbsup] ${signedIn
        ? 'Open a Marketplace listing with a live preview. Try a task with sample data in a temporary copy, separate from the apps in your workspace.'
        : 'Choose Try live demo on the homepage if available. In App catalogue, search by task and choose Try app. Switch to Installed examples to explore the demo workspace. Use sample data only.'}
      <reply>How do I find an app?</reply>
      <reply>How does the sandbox work?</reply>
      <reply>Can I change the colours and logo?</reply>
    </template>
  </category>

  <category>
    <pattern># SANDBOX # | # SANDBOXES # | # LIVE PREVIEW # | # TRY APP # | # RESET SANDBOX # | # DEMO DATA # | # DEMO RECORDS # | # FULL SCREEN # | # FULLSCREEN # | # MOBILE PREVIEW # | # PREVIEW APP # | # LIVE SANDBOXES #</pattern>
    <template>
      ${focus('pack-overview', 'demo-apps', 'marketplace-catalog', 'live-demo')}[nod] A sandbox is a temporary copy. Try a sample record there without changing your business data. Use Full screen if the preview is small. Reset sandbox starts over and discards your test records.
      <reply>Can I change the colours and logo?</reply>
      <reply>How do I install an app?</reply>
    </template>
  </category>

  <category>
    <pattern># MOBILE VERSION # | # ON MY PHONE # | # ON A PHONE # | # MOBILE PHONE # | # PREVIEW WIDTH # | # ON A TABLET #</pattern>
    <template>
      [nod] Open a demo app in your phone’s browser to try the layout at its actual size. On a larger screen, use the preview width controls where available to compare desktop and mobile.
      <reply>How does the sandbox work?</reply>
      <reply>Can I change the colours and logo?</reply>
    </template>
  </category>

  <category>
    <pattern># COLOURS # | # COLORS # | # COLOUR SCHEME # | # COLOR SCHEME # | # BRAND # | # BRANDING # | # LOGO # | # APP DESIGN # | # COLOUR PICKER # | # COLOR PICKER # | # CUSTOMISE AN APP # | # CUSTOMIZE AN APP # | # MAKE IT YOURS #</pattern>
    <template>
      [smile] In a supported preview, open Try colours and logo. Pick a scheme, choose an icon or upload a logo, then choose Apply preview. Closing or reloading clears the design. To keep it, use App colours and logo in your own app settings and choose Save app design.
      <reply>How does the sandbox work?</reply>
      <reply>How do I install an app?</reply>
    </template>
  </category>

  <category>
    <pattern># INSTALL # | # INSTALL APP # | # INSTALL AN APP # | # INSTALL A SOFTN APP # | # INSTALL PACK # | # GET AN APP # | # ADD AN APP # | # SIGN UP # | # CREATE AN ACCOUNT # | # SIGN IN #</pattern>
    <template>
      ${focus('install-app', 'pack-install-review', 'marketplace-catalog', 'apps-toolbar')}[nod] Open the app in the Marketplace and sign in or create your own account. Check its details, choose the install option and review the requested access before confirming. Your installed app will appear under Apps.
      <reply>Where are my apps?</reply>
      <reply>Can I change the colours and logo?</reply>
      <reply>What is a business suite?</reply>
    </template>
  </category>

  <category>
    <pattern># MY APPS # | # HOME # | # HOME PAGE # | # WORKSPACE HOME # | # MY DASHBOARD # | # WHERE IS THE DASHBOARD # | # INSTALLED APPS # | # RECENT APPS #</pattern>
    <template>
      ${focus('apps-toolbar', 'demo-nav', 'home-apps', 'sidebar-nav')}[nod] ${signedIn
        ? 'Home shows recent work. Open Apps for your full list. Choose an app to work in it, or use its management controls to change settings.'
        : 'The demo has an App catalogue and Installed examples. Sign in to your own account to open Home and manage your apps.'}
      <reply>How do I find an app?</reply>
      <reply>How do I build an app in Studio?</reply>
      <reply>Can I change the colours and logo?</reply>
    </template>
  </category>

  <!-- 3. Suite discovery, installation and data access are separate decisions -->
  <category>
    <pattern># SUITE # | # SUITES # | # INDUSTRY SUITES # | # BROWSE SUITES # | # BUSINESS SUITE # | # BUSINESS SUITES # | # BUNDLE # | # SUITE WORKFLOWS # | # WORKFLOW OPTIONS # | # SUITE EXTENSIONS #</pattern>
    <template>
      ${focus('suite-workflow', 'suite-options', 'suite-search', 'industry-list')}[nod] A business suite groups apps for one industry. On the homepage, choose Browse by industry, then Explore business suites. Open a suite to compare its workflow, apps and proposed connections, and check if installation is available.
      <reply>Can I install a suite?</reply>
      <reply>Who approves connections?</reply>
      <reply>How do I find an app?</reply>
    </template>
  </category>

  <category>
    <pattern># INSTALL A SUITE # | # INSTALL SUITE # | # INSTALL SUITES # | # INSTALL A BUSINESS SUITE # | # CREATE A BUSINESS # | # SELECT A SITE # | # CREATE A SITE # | # SUITE INSTALLATION # | # SUITE PAUSED # | # SUITES READY # | # ARE SUITES AVAILABLE # | # ARE THE SUITES AVAILABLE # | # SUITE INSTALLS # | # INSTALLATION PAUSED # | # INSTALLATION DISABLED # | # SUITE INSTALLATION PAUSED # | # INSTALLATION IS PAUSED # | # ONE CLICK # | # INSTALL THIS SUITE # | # INSTALL THE SUITE #</pattern>
    <template>
      ${focus('suite-target', 'suite-options', 'suite-search')}[nod] Check the installation panel on the suite. If it says suite installation is paused, you can still browse the workflow and try individual apps in the Marketplace. When installation is available, sign in, check the business and site, then review the plan before confirming.
      <reply>How do I install an app?</reply>
      <reply>Who approves connections?</reply>
      <reply>Where is installation history?</reply>
    </template>
  </category>

  <category>
    <pattern># CONNECTION # | # CONNECTIONS # | # APP CONNECTIONS # | # SHARING DATA # | # SHARE DATA # | # DATA SHARING # | # SHARING PERMISSIONS # | # APPROVE CONNECTIONS # | # CONNECT APPS # | # SUITE PERMISSIONS #</pattern>
    <template>
      ${focus('suite-permissions', 'suite-connections', 'suite-workflow')}[nod] Installing a suite grants no access to records. When setup is available, the owner checks the source, destination, matched records and permissions for each direction. Only approve sharing your team needs. Some actions also need a separate reviewer.
      <reply>Who reviews requests?</reply>
      <reply>Can I install a suite?</reply>
    </template>
  </category>

  <category>
    <pattern># REVIEW REQUEST # | # REVIEW REQUESTS # | # WHO REVIEWS # | # REVIEWER # | # INDEPENDENT REVIEW # | # APPROVALS # | # HANDOFF #</pattern>
    <template>
      ${focus('suite-independent', 'suite-handoff', 'suite-setup-step', 'suite-connections')}[nod] A review request is pending work. Check what the destination app would receive before deciding. If independent review is required, a different authorised person must review it. Check the destination for the final result.
      <reply>Who approves connections?</reply>
      <reply>Where is installation history?</reply>
    </template>
  </category>

  <category>
    <pattern># INSTALLATION HISTORY # | # INSTALLATION PROGRESS # | # INSTALLATION STATUS # | # SUITE HISTORY # | # REOPEN A SUITE # | # REPAIR A SUITE #</pattern>
    <template>
      ${focus('suite-nav', 'suite-list')}[nod] For an existing suite, sign in to the same server workspace and open Installation history from Business suites. Reopen the installation to check progress and any setup or recovery steps before starting a second copy.
      <reply>Who approves connections?</reply>
      <reply>Can I install a suite?</reply>
    </template>
  </category>

  <category>
    <pattern># PLUGIN # | # PLUGINS # | # MODULAR PLUGIN # | # MODULAR PLUGINS # | # EXTENSIONS #</pattern>
    <template>
      ${focus('marketplace-catalog')}[smile] A modular plugin adds features to a compatible app. If this Marketplace offers plugins, check the listing and permissions before you install. App owners can manage supported plugins in app settings.
      <reply>Can I sell my own apps?</reply>
      <reply>How do live sandboxes work?</reply>
    </template>
  </category>

  <category>
    <pattern># SELL # | # SELL ON THE MARKETPLACE # | # SELL AN APP # | # PUBLISH TO MARKETPLACE # | # LISTING # | # LICENSE # | # LICENSES # | # PACK # | # PACKS #</pattern>
    <template>
      ${focus('marketplace-catalog')}[cheerful] A Marketplace listing lets others discover your app. If publishing is available on this server, open the seller tools and check visibility, licence and preview options. Use sample records for a public demo.
      <reply>How do modular plugins work?</reply>
      <reply>How do I build an app in Studio?</reply>
    </template>
  </category>

  <!-- 4. Form Builder Deep Dive -->
  <category>
    <pattern># FORM BUILDER # | # BUILD A FORM # | # CREATE A FORM # | # EDIT A FORM # | # BUILDER #</pattern>
    <template>
      ${focus('builder-canvas')}[cheerful] Add a question from the palette, arrange it on the canvas and open Field Settings for validation. Preview the form and submit a test response before sharing it.
      <reply>Take me on a tour</reply>
      <reply>What field types exist?</reply>
      <reply>How do scripts and conditional logic work?</reply>
    </template>
  </category>

  <category>
    <pattern># FIELD TYPE # | # FIELD TYPES # | # PALETTE # | # QUESTIONS # | # SIGNATURE # | # HIDDEN FIELD # | # LOCATION # | # GPS # | # FILE UPLOAD # | # PHONE FIELD #</pattern>
    <template>
      ${focus('builder-palette')}[nod] Choose text for a name, a date for a booking or a dropdown for a service. The palette also includes linked records, calculations, file uploads, signatures and location fields.
      <reply>How do linked records work?</reply>
      <reply>How do calculated fields work?</reply>
      <reply>How do scripts and conditional logic work?</reply>
    </template>
  </category>

  <category>
    <pattern># CALCULATED # | # FORMULA # | # FORMULAS # | # EXPRESSION # | # EXPRESSIONS #</pattern>
    <template>
      ${focus('builder-properties')}[smile] A calculated field updates as answers change. Try multiplying quantity by unit price, then preview the form with empty values and a sample order.
      <reply>How do scripts and conditional logic work?</reply>
      <reply>What is ZIPP?</reply>
    </template>
  </category>

  <category>
    <pattern># CONDITIONAL # | # LOGIC # | # BRANCHING # | # SKIP LOGIC # | # VALIDATION # | # SCRIPT # | # SCRIPTS # | # ONSUBMIT # | # ZIPP #</pattern>
    <template>
      ${focus('builder-properties')}[thumbsup] Use Field Settings to show a question only when it applies. For example, request a delivery address when someone chooses delivery. For custom rules, FormLogic runs supported scripts in a sandbox called ZIPP.
      <reply>How do calculated fields work?</reply>
      <reply>What can Flows automate?</reply>
    </template>
  </category>

  <category>
    <pattern># FOCUSED MODE # | # CLASSIC MODE # | # PROGRESS BAR # | # SINGLETON # | # SINGLE RECORD # | # FORM SETTINGS # | # KEYBOARD SHORTCUT # | # SHORTCUTS # | # VERSION HISTORY #</pattern>
    <template>
      ${focus('builder-toolbar')}[nod] Use form settings to adjust how questions appear. Focused mode shows one at a time. Classic mode lets people scan the page. Check your changes in Preview.
      <reply>How do I publish or share a form?</reply>
      <reply>How do custom screens work?</reply>
    </template>
  </category>

  <category>
    <pattern># PUBLISH # | # SHARE A FORM # | # SHARE # | # EMBED # | # IFRAME # | # PUBLIC LINK # | # QR #</pattern>
    <template>
      ${focus('builder-toolbar')}[cheerful] Preview the form, check who can respond, then publish it. Use Share to copy the link or find the embed options. Test the link with the access a respondent would have.
      <reply>How do roles and custom domains work?</reply>
      <reply>How do I export data?</reply>
    </template>
  </category>

  <category>
    <pattern># PUBLISH MY APP # | # PUBLISH AN APP # | # PUBLISH APP #</pattern>
    <template>
      ${focus('studio-nav')}[nod] In App Studio, check your screens, members and roles. Open the review step to resolve any warnings before publishing. Then open the app with a member account to confirm the intended access.
      <reply>How do roles and custom domains work?</reply>
      <reply>How do custom screens work?</reply>
    </template>
  </category>

  <!-- 5. App Studio, Custom Screens, Themes, Roles & Domains -->
  <category>
    <pattern># CREATE AN APP # | # BUILD AN APP # | # BUILD MY OWN APP # | # APP STUDIO # | # BUILD AN APP IN STUDIO #</pattern>
    <template>
      ${focus('create-app')}[smile] Open Apps and choose Create app. For a forms app, App Studio guides you through data, screens and access. You can also start with a SoftN template or upload your own project.
      <reply>How do custom screens work?</reply>
      <reply>How do I customize my app icon and theme?</reply>
      <reply>How do roles and custom domains work?</reply>
    </template>
  </category>

  <category>
    <pattern># CUSTOM SCREEN # | # CUSTOM SCREENS # | # HOME STUDIO # | # APP HOME # | # SCREEN STUDIO #</pattern>
    <template>
      ${focus('studio-nav')}[thumbsup] Use a custom screen to give a team its own view of records. Start with a small task such as showing today’s jobs. Preview it with sample records, then check access before publishing.
      <reply>How do dashboards and charts work?</reply>
      <reply>How do SoftN apps and forms work together?</reply>
    </template>
  </category>

  <category>
    <pattern># ICON # | # THEME # | # APPEARANCE # | # CUSTOMIZE MY APP # | # CUSTOMISE MY APP # | # ACCENT COLOR # | # FONT # | # DARK MODE # | # LIGHT MODE #</pattern>
    <template>
      ${focus('app-icon-picker')}[nod] In App Settings, open Appearance to choose an icon, logo and accent colour. Preview the result and save your changes. For a catalogue app, look for App colours and logo in its SoftN settings.
      <reply>How do menu links and navigation work?</reply>
      <reply>How do roles and custom domains work?</reply>
    </template>
  </category>

  <category>
    <pattern># MENU # | # MENU LINK # | # MENU LINKS # | # NAVIGATION # | # HIDE NAV # | # STARTING SCREEN # | # SIDEBAR #</pattern>
    <template>
      ${focus('app-settings-tabs')}[smile] In App Settings, open Navigation to choose where people start and which links they see. Check the result with a member account. Use roles to control who can access each resource.
      <reply>How do I customize my app icon and theme?</reply>
      <reply>How do roles and custom domains work?</reply>
    </template>
  </category>

  <category>
    <pattern># ROLE # | # ROLES # | # PERMISSION # | # PERMISSIONS # | # MEMBERS # | # INVITE # | # CUSTOM DOMAIN # | # CUSTOM DOMAINS # | # PWA # | # OFFLINE #</pattern>
    <template>
      [nod] Use roles to separate people who submit records from those who can review, edit or export them. Check permissions before inviting members. A custom domain changes the address people use to reach the app.
      <reply>How do I connect a shared SQLite database?</reply>
      <reply>How do external API keys work?</reply>
    </template>
  </category>

  <!-- 6. Data, Linked Records, Charts, Reports & Exports -->
  <category>
    <pattern># LINKED RECORD # | # LINKED RECORDS # | # RELATIONS # | # RELATIONSHIPS # | # FOREIGN KEY # | # LOOKUP #</pattern>
    <template>
      [nod] A linked record connects one entry to an existing one. For example, add a customer picker to a booking so staff can choose a customer without retyping their details.
      <reply>How do dashboards and charts work?</reply>
      <reply>How do I export data?</reply>
    </template>
  </category>

  <category>
    <pattern># RESPONSES # | # SUBMISSIONS # | # SUBMISSION # | # FIND A RESPONSE #</pattern>
    <template>
      ${focus('platform')}[nod] Open the form’s Responses view. Search for a value, narrow the dates or filter by status. Open one result to check its answers.
      <reply>How do charts work?</reply>
      <reply>How do I export data?</reply>
    </template>
  </category>

  <category>
    <pattern># DASHBOARD # | # DASHBOARDS # | # CHART # | # CHARTS # | # REPORT # | # REPORTS # | # ANALYTICS # | # WIDGET # | # WIDGETS #</pattern>
    <template>
      [thumbsup] In Analytics, look for patterns such as a spike in bookings. Open a chart segment to inspect its records where available. Responses lets you check individual submissions and their status.
      <reply>How do I export data?</reply>
      <reply>How do linked records work?</reply>
    </template>
  </category>

  <category>
    <pattern># EXPORT # | # IMPORT # | # CSV # | # JSON # | # DOWNLOAD SQLITE # | # SPREADSHEET #</pattern>
    <template>
      [thumbsup] Open Responses, check the filters and choose an available export format such as CSV. For a spreadsheet import, use Import CSV and review the columns. Private encrypted forms have different import and export options.
      <reply>How do private encrypted forms work?</reply>
      <reply>How do backups work?</reply>
    </template>
  </category>

  <!-- 7. Flows, Automations, Diagrams & Blueprints -->
  <category>
    <pattern># FLOW # | # FLOWS # | # AUTOMATION # | # AUTOMATIONS # | # TRIGGER # | # TRIGGERS # | # WEBHOOK # | # WEBHOOKS # | # SCHEDULE # | # CRON #</pattern>
    <template>
      ${focus('flows-canvas')}[cheerful] Start with a trigger, such as a new enquiry. Add a condition and an action for each outcome. Test the flow with sample data, then check the run history before turning it on for customers.
      <reply>How do Blueprints and Diagrams work?</reply>
      <reply>What are OAIY Desktop and Aokie?</reply>
      <reply>How do external API keys work?</reply>
    </template>
  </category>

  <category>
    <pattern># DIAGRAM # | # DIAGRAMS # | # BLUEPRINT # | # BLUEPRINTS # | # SKETCH #</pattern>
    <template>
      [smile] Open Diagrams to sketch how forms, apps and automations fit together. Use a blueprint to discuss the workflow before making changes in your workspace.
      <reply>What can Flows automate?</reply>
      <reply>How does Site AI chat work?</reply>
    </template>
  </category>

  <!-- 8. Site AI Chat, MCP, OAIY Desktop & Aokie -->
  <category>
    <pattern># SITE AI # | # AI CHAT # | # CHAT WIDGET # | # FOLLOW AI # | # CO-CREATION # | # AI ASSISTANT #</pattern>
    <template>
      [cheerful] Use AI Chat if your workspace has an AI provider connected. Start with one task, such as drafting a booking form. Review the proposed fields, actions and access before applying changes.
      <reply>How do API keys and MCP work?</reply>
      <reply>What are OAIY Desktop and Aokie?</reply>
    </template>
  </category>

  <category>
    <pattern># API # | # API KEY # | # API KEYS # | # MCP # | # CLAUDE # | # CHATGPT # | # EXTERNAL API # | # BEARER # | # OAUTH #</pattern>
    <template>
      [thumbsup] Create a scoped API key for a service that needs a specific action. For a compatible AI assistant, use the MCP connection instructions and review the requested access. Keep keys private and revoke access you no longer use.
      <reply>How does Site AI chat work?</reply>
      <reply>What can Flows automate?</reply>
    </template>
  </category>

  <category>
    <pattern># WITHOUT AI # | # NEED AI # | # REQUIRE AI # | # OPTIONAL AI # | # WITHOUT AOKIE # | # WITHOUT OAIY # | # WITHOUT A PHONE # | # AI OPTIONAL # | # TURN OFF AI #</pattern>
    <template>
      ${focus('pricing')}[nod] You can use the apps, build forms and run ordinary workflows without AI. Aokie needs a compatible phone and OAIY for calls. This website guide is separate and optional too.
      <reply>How do I find an app?</reply>
      <reply>What is Aokie?</reply>
    </template>
  </category>

  <category>
    <pattern># AOKIE # | # PHONE RECEPTIONIST # | # RECEPTIONIST # | # CALLS # | # VOICE CALL # | # PHONE CALL # | # HANDLE NEW REQUESTS #</pattern>
    <template>
      ${focus('aokie', 'how-it-works')}[wave] Aokie is an optional phone receptionist that runs with OAIY. It can pass call details to FormLogic. Supported bookings need caller confirmation, and food orders go to staff for review. You can use FormLogic without a phone or AI.
      <reply>Play the Aokie demo</reply>
      <reply>Can Aokie book a room?</reply>
      <reply>Can Aokie take food orders?</reply>
      <reply>How do I set up Aokie?</reply>
    </template>
  </category>

  <category>
    <pattern># VOICE DEMO # | # AOKIE DEMO # | # REAL PHONE CALL # | # CALL DEMO # | # HEAR THE DEMO # | # SALON CALL # | # SALON DEMO # | # SALON BOOKING # | # AUDIO DEMO # | # HAIRCUT # | # TRANSCRIPT # | # PLAY THE DEMO # | # PLAY AOKIE # | # DEMO CALL # | # SAMPLE CALL # | # HEAR A CALL #</pattern>
    <template>
      ${focus('aokie-demo', 'how-it-works')}[smile] On the homepage, choose Play Aokie demo or Read transcript. Listen for the haircut request. It arrives in Salon Studio marked For review, so the team still needs to follow up. The example makes no real booking.
      <reply>Can Aokie book a room?</reply>
      <reply>Can Aokie take food orders?</reply>
      <reply>How do I set up Aokie?</reply>
    </template>
  </category>

  <category>
    <pattern># DOG WALK # | # DOG WALKING # | # DOG WALKS # | # BOOK A WALK # | # WALK REQUEST # | # BOOK WALKS #</pattern>
    <template>
      [nod] In Dog Walking, set your hours and enable phone bookings. With a compatible Aokie desk and OAIY connected, select Use automatic bookings and save the brief. Aokie checks the schedule and books only after the caller confirms. Choose Use requests only if you prefer to review each walk.
      <reply>How do I set up Aokie?</reply>
      <reply>Can Aokie book a room?</reply>
    </template>
  </category>

  <category>
    <pattern># BOOK A ROOM # | # HOW DOES BOOKING WORK # | # RESERVE A ROOM # | # BOOKINGS # | # PHONE BOOKINGS # | # RESERVE EQUIPMENT # | # BOOK EQUIPMENT # | # AVAILABILITY # | # EQUIPMENT # | # ROOMS # | # MAKE A BOOKING # | # BOOK APPOINTMENTS # | # TRY MORE CALLS # | # BOOK AN APPOINTMENT # | # APPOINTMENTS #</pattern>
    <template>
      ${focus('aokie', 'how-it-works')}[nod] In the Aokie example, choose Rooms or Equipment. Pick an available time or day and confirm. It’s a simulation. On a configured phone line, Aokie checks availability in a supported app and waits for the caller to confirm before booking.
      <reply>Can Aokie take food orders?</reply>
      <reply>How do I set up Aokie?</reply>
    </template>
  </category>

  <category>
    <pattern># FOOD # | # FOOD ORDERS # | # FOOD ORDER # | # ORDER FOOD # | # TAKE ORDERS # | # PHONE ORDERS # | # PHONE ORDERING # | # AOKIE DO WITH AN ORDER # | # PHONE ORDER # | # ORDERING DEMO # | # PIZZA # | # PICKUP ORDER # | # TAKEAWAY # | # KITCHEN # | # STAFF REVIEW #</pattern>
    <template>
      ${focus('aokie', 'how-it-works')}[nod] Choose Food in the Aokie example, check the pizzas and select Send for staff review. That simulates the handoff to Food Orders. In a connected business, staff review the order before it reaches the kitchen.
      <reply>Can Aokie book a room?</reply>
      <reply>How do I set up Aokie?</reply>
    </template>
  </category>

  <category>
    <pattern># HARDWARE # | # BLUETOOTH # | # DONGLE # | # AOKIE REQUIREMENTS # | # WHAT DO I NEED FOR AOKIE # | # AOKIE HARDWARE #</pattern>
    <template>
      ${focus('requirements', 'aokie')}[nod] For live calls, check the hardware requirements in Explore Aokie. You’ll need OAIY Desktop on Windows, the Aokie release, a compatible phone and a supported USB Bluetooth adapter. You can try the homepage examples without that equipment.
      <reply>How do I set up Aokie?</reply>
      <reply>Play the Aokie demo</reply>
    </template>
  </category>

  <category>
    <pattern># AOKIE PRIVACY # | # AOKIE SECURE # | # AOKIE PRIVATE # | # CALL RECORDINGS # | # CALL PRIVACY # | # CALL DATA #</pattern>
    <template>
      ${focus('privacy', 'aokie')}[nod] Local providers can process calls on your computer. Remote providers receive the inputs you send them. Check who can access the records in FormLogic, how long you retain them and how you inform callers before taking calls.
      <reply>How do I set up Aokie?</reply>
      <reply>What is OAIY Desktop?</reply>
    </template>
  </category>

  <category>
    <pattern># AOKIE NOT PICKING UP # | # AOKIE NOT ANSWERING # | # TROUBLESHOOT AOKIE # | # AOKIE NOT WORKING # | # MISSED CALL #</pattern>
    <template>
      ${focus('troubleshooting', 'aokie')}[nod] Check that your phone is paired and the Aokie desk is open. Check the voice and language services in OAIY, then use Troubleshooting in the Aokie setup guide. Make a test call before taking customer calls.
      <reply>How do I set up Aokie?</reply>
      <reply>What is OAIY Desktop?</reply>
    </template>
  </category>

  <category>
    <pattern># SET UP AOKIE # | # CONNECT AOKIE # | # AOKIE SETUP # | # AOKIE STARTER # | # ENABLE AOKIE # | # ENABLE THE RECEPTIONIST # | # TEST THE AI RECEPTIONIST # | # TEST AOKIE # | # PHONE SETUP # | # SET UP THE RECEPTIONIST # | # TEST CALL # | # PAIR MY PHONE # | # PAIR YOUR PHONE #</pattern>
    <template>
      ${focus('setup', 'requirements', 'aokie')}[nod] Open Explore Aokie to check the equipment and setup steps. As the app owner, open Aokie receptionist in a supported app. Choose the starter, review who can see the records and check the brief. Pair your phone with OAIY and make a test call with a willing caller. Sharing records alone won’t answer calls.
      <reply>What do I need for Aokie?</reply>
      <reply>What is OAIY Desktop?</reply>
      <reply>Can Aokie book a room?</reply>
      <reply>Can Aokie take food orders?</reply>
    </template>
  </category>

  <category>
    <pattern># OAIY # | # OAIY DESKTOP # | # LOCAL AI # | # OLLAMA # | # TUNNEL # | # PAIRED # | # LINKED DESKTOP #</pattern>
    <template>
      ${focus('desktop', 'requirements')}[nod] OAIY Desktop links a computer to your workspace for local AI and supported automations. It also runs the Aokie receptionist. Keep the linked computer running for tasks that depend on it. The website guide works separately.
      <reply>How do I set up Aokie?</reply>
      <reply>How do I connect my AI?</reply>
    </template>
  </category>

  <category>
    <pattern># CONNECT MY AI # | # CONNECT AN AI # | # BRING MY OWN AI # | # AI SETUP # | # BUILD WITH AI # | # CONNECT YOUR AI # | # AI PROVIDER #</pattern>
    <template>
      ${focus('ai-connect', 'ai-workspace', 'portable-apps')}[smile] Open guided AI setup in Settings or follow Build with your own AI. Choose the workspace and provider, check the requested access, then describe one task to try. Ask to review any proposed changes before publishing.
      <reply>How do API keys and MCP work?</reply>
      <reply>What is OAIY Desktop?</reply>
    </template>
  </category>

  <category>
    <pattern># TERMS # | # PRIVACY POLICY # | # CONTACT SUPPORT # | # GET SUPPORT #</pattern>
    <template>
      [nod] The homepage footer has links to Privacy, Terms and Support. If you need help, describe the page and what happened. Leave passwords, API keys and customer details out of your message.
      <reply>What can you teach me?</reply>
    </template>
  </category>

  <category>
    <pattern># PRICING # | # PRICE # | # PLANS # | # COST # | # FREE # | # FREE TRIAL # | # HOW MUCH # | # AI RECEPTIONIST COST # | # SUBSCRIPTION #</pattern>
    <template>
      ${focus('pricing')}[nod] You can start a free workspace without a credit card. Check Pricing on the homepage for current options. AI is optional and external providers may charge separately.
      <reply>Can I self-host FormLogic?</reply>
      <reply>How do I connect my AI?</reply>
    </template>
  </category>

  <category>
    <pattern># LOCAL BRIDGE # | # LOCAL DATABASE # | # LOCAL IMPORT # | # DATABASE BRIDGE #</pattern>
    <template>
      ${focus('db-import-steps')}[nod] The local bridge runs on your own computer. Connect it only to a database you are authorised to use. Check which tables and rows you selected before you send data to the workspace.
      <reply>How do I import an existing database?</reply>
      <reply>How do linked records work?</reply>
    </template>
  </category>

  <!-- 9. Security, Privacy, E2EE, Backups & Self-Hosting -->
  <category>
    <pattern># ENCRYPT # | # ENCRYPTED # | # ENCRYPTION # | # PRIVATE FORM # | # PRIVATE FORMS # | # VAULT # | # E2EE # | # LIBSODIUM #</pattern>
    <template>
      [nod] Private forms encrypt answers in the browser before upload. Unlock your vault to read them. Keep your recovery details safe and check which reporting and export features are available for encrypted records.
      <reply>How do backups work?</reply>
      <reply>Can I self-host FormLogic?</reply>
    </template>
  </category>

  <category>
    <pattern># BACKUP # | # BACKUPS # | # RESTORE # | # RECYCLE BIN # | # TRASH # | # AUDIT # | # 2FA # | # TWO FACTOR # | # SECURITY #</pattern>
    <template>
      [thumbsup] In Settings, check your backup options before a major change. Store the archive and its passphrase safely. To recover an item you recently removed, check Trash first.
      <reply>How do private encrypted forms work?</reply>
      <reply>Can I self-host FormLogic?</reply>
    </template>
  </category>

  <category>
    <pattern># SELF HOST # | # MY OWN COMPUTER # | # MY OWN SERVER # | # SELF HOSTING # | # DOCKER # | # UBUNTU # | # APACHE # | # NGINX # | # DOCTOR #</pattern>
    <template>
      ${focus('pricing')}[thumbsup] Open Docs and follow Host FormLogic yourself for server requirements and setup. Before inviting a team, check the site with Doctor, configure the required workers and test restoring a backup.
      <reply>How do backups work?</reply>
      <reply>Take me on a tour</reply>
    </template>
  </category>

  <!-- 9b. Database Schema & Batch Data Import -->
  <category>
    <pattern># IMPORT DATABASE # | # IMPORT AN EXISTING DATABASE # | # MIGRATE DATABASE # | # MYSQL # | # POSTGRES # | # POSTGRESQL # | # MSSQL # | # SQL SERVER # | # PRISMA # | # BATCH IMPORT # | # BRING DATA #</pattern>
    <template>
      ${focus('db-import-workspace')}[thumbsup] Open Import database, load your schema and review the suggested forms and links. Test with a small batch first. Check that child records point to the right parent before importing the rest.
      <reply>How do linked records work?</reply>
      <reply>Take me on a tour</reply>
    </template>
  </category>

  <!-- 9c. Long forms and saved progress -->
  <category>
    <pattern># BIG FORM # | # LARGE FORM # | # MEDICAL FORM # | # HOSPITAL # | # PATIENT INTAKE # | # SECTIONS # | # SECTION # | # SAVE PROGRESS # | # RESUME # | # SAVE JSON # | # LOAD JSON # | # FILL WITH AI # | # PUBLIC MCP # | # DEVICE LOGIN # | # SAVE A DRAFT #</pattern>
    <template>
      [thumbsup] Break a long form into sections so people can review one topic at a time. Where Save and Load are offered, keep the progress file private. Check every answer before submitting, including any AI suggestions.
      <reply>How does MCP work?</reply>
      <reply>What field types exist?</reply>
    </template>
  </category>

  <category>
    <pattern># VOICE # | # NEURAL VOICE # | # VOICE PRIVACY # | # CHANGE THE MODEL # | # YOUR VOICE # | # CHANGE YOUR VOICE # | # NEURAL # | # SPEECH # | # CLASSIC VOICE # | # CAPTIONS # | # MUTE YOU # | # TTS # | # SPEAK # | # GUIDE SOUND #</pattern>
    <template>
      ${focus('settings-guide')}[smile] My speech runs in your browser. The neural voice downloads about five megabytes when needed. In Settings, open Workspace and find Interactive guide. Select Classic to skip the model download, or turn speech off for captions only.
      <reply>How do I customise you?</reply>
      <reply>How do I move or hide you?</reply>
    </template>
  </category>

  <!-- 10. Interactive guide controls -->
  <category>
    <pattern># STOP THE TOUR # | # END THE TOUR # | # TOUR CONTROLS # | # EXIT TOUR # | # FINISH THE TOUR # | # BACK TO CHAT #</pattern>
    <template>
      [nod] Use Next and Back to move through the tour. Choose Finish to end it. If you’re looking at one highlighted feature, choose Back to chat to return to your questions.
      <reply>How do I move or hide you?</reply>
      <reply>What can you teach me?</reply>
    </template>
  </category>

  <category>
    <pattern># MOVE YOU # | # DRAG YOU # | # HIDE YOU # | # TURN OFF THE GUIDE # | # REMOVE THE GUIDE # | # HIDE THE GUIDE # | # DISMISS # | # IN THE WAY # | # CLOSE YOU #</pattern>
    <template>
      [smile] Drag me or my chat panel out of the way. Use the guide button to hide me or bring me back. My position and preferences are saved in this browser.
      <reply>How do I customise you?</reply>
      <reply>Take me on a tour</reply>
    </template>
  </category>

  <category>
    <pattern># INTERACTIVE GUIDE # | # BOT.COMPUTER # | # FORMLOGIC GUIDE # | # GUIDE BUTTON # | # ACTIVATE THE BOT # | # TRY THE BOT # | # ENABLE THE GUIDE # | # WHO ARE YOU # | # CUSTOMIZE YOU # | # CUSTOMISE YOU # | # AIML # | # CHANGE YOUR LOOK # | # AVATAR # | # 3D # | # 2D # | # FULL BODY #</pattern>
    <template>
      ${focus('settings-guide')}[wave] I’m the optional FormLogic guide from bot.computer. Use the guide button to show or hide me. In Settings, choose Workspace and find Interactive guide to change my character, framing or voice. These preferences apply in this browser.
      <reply>How do I change your voice?</reply>
      <reply>How do I move or hide you?</reply>
      <reply>Take me on a tour</reply>
    </template>
  </category>

  <category>
    <pattern># THANK # | # THANKS # | # AWESOME # | # COOL # | # NICE #</pattern>
    <template>
      <random>
        <li>[cheerful] You're so welcome! Let me know whenever you want a tour or have another FormLogic question.</li>
        <li>[smile] Happy to help! Drag me aside anytime, or ask me about any feature you're exploring.</li>
        <li>[thumbsup] Anytime! Have fun building with FormLogic!</li>
      </random>
    </template>
  </category>

  <!-- Helpful synonym shortcuts via SRAI -->
  <category>
    <pattern>HOW DO FORMS AND APPS CONNECT</pattern>
    <template><srai>HOW DO SOFTN APPS AND FORMS WORK TOGETHER</srai></template>
  </category>
  <category>
    <pattern>HOW DO I CONNECT A SHARED SQLITE DATABASE</pattern>
    <template><srai>SHARED SQLITE</srai></template>
  </category>
  <category>
    <pattern>HOW DO I SHARE SQLITE WITH FORMS</pattern>
    <template><srai>SHARED SQLITE</srai></template>
  </category>
  <category>
    <pattern>WHAT ARE OAIY DESKTOP AND AOKIE</pattern>
    <template><srai>OAIY DESKTOP</srai></template>
  </category>
  <category>
    <pattern>HOW DO I IMPORT OR EXPORT DATA</pattern>
    <template><srai>EXPORT CSV JSON SQLITE</srai></template>
  </category>
  <category>
    <pattern>HOW DO I CUSTOMIZE OR MOVE YOU</pattern>
    <template><srai>MOVE YOU</srai></template>
  </category>

  <!-- Friendly FormLogic-aware fallback when no specific pattern matches -->
  <category>
    <pattern>*</pattern>
    <template>
      [hmm] I’m not sure about that. Choose a suggestion below, or ask me to show you around this page.
${chips.map(c => `      <reply>${escapeXmlText(c)}</reply>`).join('\n')}
    </template>
  </category>
${extraCategories ? `\n${extraCategories}\n` : ''}
</aiml>`;

  return {
    section,
    greeting,
    aimlXml,
    facts: {
      about: 'FormLogic helps teams manage bookings, orders and daily tasks with apps, forms and automations. Aokie is an optional phone receptionist.',
      pricing: 'You can start free, use your own AI provider or host FormLogic yourself. Check Pricing for the options on this site.',
      website: typeof window !== 'undefined' ? window.location.origin : 'https://formlogic.com',
    },
  };
}

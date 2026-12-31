// The public site's styles, for its header, its footer and every page that has them. Pages are loaded one at
// a time, so a page that did not ask for these showed its header bare. They stay together and in this order:
// where two rules are equally specific the later file is meant to win, whichever page is opened first.
import '../../styles/landing-v2.css';
import '../../styles/landing-refresh.css';
import '../../styles/landing-guides.css';
import '../../styles/landing-hero.css';

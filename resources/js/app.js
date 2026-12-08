// Public site bundle (marketing + auth pages). Never loaded on menu pages or in the panels.
import './bootstrap';
import { startAlpine } from './lib/alpine';
import { startReveal } from './lib/reveal';
import { startGoogleTag } from './lib/google-tag';
import { registerSetupWizard } from './lib/setup-wizard';
import { registerBlog } from './lib/blog';

registerSetupWizard();
registerBlog();
startAlpine();
startReveal();
startGoogleTag();

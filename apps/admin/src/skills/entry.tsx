// D36 lazy chunk (vite.skills.config.ts): admin.js loads it when Context → Skills or Rules opens.
import { RulesTab } from './RulesTab';
import { SkillsTab } from './SkillsTab';
import './skills.css';

window.FlareoSkills = { SkillsTab, RulesTab };

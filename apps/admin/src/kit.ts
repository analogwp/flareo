/**
 * D36: what the lazy Skills/Rules chunk (src/skills, vite.skills.config.ts) takes from admin.js, as
 * window.FlareoAdminKit. The chunk imports these by name from ../ui and ../api; its build maps both to this object.
 */
import type { ReactElement } from 'react';
import { contextUrl, del, errorText, get, post, put } from './api';
import { Icon, LoadError, Modal, Notice, SkeletonRows, showToast } from './ui';

export const KIT = { contextUrl, del, errorText, get, post, put, Icon, LoadError, Modal, Notice, SkeletonRows, showToast };

declare global {
	interface Window {
		FlareoAdminKit?: typeof KIT;
		FlareoSkills?: { SkillsTab: () => ReactElement; RulesTab: () => ReactElement };
	}
}

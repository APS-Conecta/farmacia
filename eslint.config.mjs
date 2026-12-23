import { recommendedJavascript } from '@nextcloud/eslint-config'

// What src/App.test.js may not read: a component's instance, props or emitted events (its header says why).
const PERSON_ONLY = [
	{ selector: "MemberExpression[property.name='vm']", message: 'App.test.js reads what a person sees, not a component instance (.vm).' },
	{ selector: 'CallExpression[callee.property.name=/^(props|findComponent|getComponent|findAllComponents|\\$emit)$/]', message: 'App.test.js drives and reads the rendered page, not a component (props, find*Component, $emit).' },
]

// Nextcloud's ESLint config as shipped (rule 13 of «Estándares de código»): its code style, Vue 3, and JavaScript in
// .vue files. The theme check is the shared style check (ci.yml's job style).
export default [
	// aps-common's js half, which make aps-sync copies and make aps-drift compares with the package.
	{ ignores: ['src/aps/'] },
	...recommendedJavascript,
	{
		files: ['src/**/*.{js,vue}'],
		rules: {
			// A rule with teeth, named so that no preset change drops it: undeclared identifiers (territorio's "Guardar
			// never submitted the form" lesson).
			'no-undef': 'error',
		},
	},
	{
		// The app-root harness reads only through what a person sees (the header of src/App.test.js): rows, fields,
		// buttons and note cards, never a component's props, instance, or emitted events.
		files: ['src/App.test.js'],
		rules: {
			'no-restricted-syntax': ['error', ...PERSON_ONLY],
		},
	},
	{
		files: ['src/**/*.vue'],
		rules: {
			// The sidebar mutates its draft prop in place: the draft is owned by App.vue and edited one record at a
			// time, and copying it back and forth would only add a second place for the two to disagree. shallowOnly
			// keeps the rule's real guard, a component reassigning a prop it does not own.
			'vue/no-mutating-props': ['error', { shallowOnly: true }],
		},
	},
]

import { recommendedJavascript } from '@nextcloud/eslint-config'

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
		files: ['src/**/*.vue'],
		rules: {
			// The sidebar mutates its draft prop in place: the draft is owned by App.vue and edited one record at a
			// time, and copying it back and forth would only add a second place for the two to disagree. shallowOnly
			// keeps the rule's real guard, a component reassigning a prop it does not own.
			'vue/no-mutating-props': ['error', { shallowOnly: true }],
		},
	},
]

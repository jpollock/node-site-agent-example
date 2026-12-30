// The shipped profiles, checked, for the tests.
import { readFileSync } from "node:fs";
import { checkProfile } from "../lib/profile.mjs";

export const rawProfile = (name) => JSON.parse(readFileSync(new URL(`../profiles/${name}.json`, import.meta.url), "utf8"));
const load = (name) => { const { profile, error } = checkProfile(rawProfile(name)); if (error) throw new Error(`${name}: ${error}`); return profile; };
export const hub = load("knowledge-hub");
export const basic = load("wordpress-basic");

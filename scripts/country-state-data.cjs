/*
 * Prints dropdown options ({label, value}) from the country-state-city
 * package as JSON. Run by App\Services\Shipping\CountryStateProvider.
 *
 *   node scripts/country-state-data.cjs countries
 *   node scripts/country-state-data.cjs states US
 *
 * Only the package's country and state modules are loaded: its main entry
 * also loads every city (several MB), which is not needed here.
 */
const [command, countryCode] = process.argv.slice(2);

const toOption = ({ name, isoCode }) => ({ label: name, value: isoCode });

let options;
if (command === 'countries') {
    options = require('country-state-city/lib/cjs/country').default.getAllCountries().map(toOption);
} else if (command === 'states' && countryCode) {
    options = require('country-state-city/lib/cjs/state').default.getStatesOfCountry(countryCode).map(toOption);
} else {
    console.error('Usage: country-state-data.cjs countries | states <country ISO code>');
    process.exit(1);
}

process.stdout.write(JSON.stringify(options));

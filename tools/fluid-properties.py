#!/usr/bin/env python3
"""Generate the importable fluid property tables (dataset type fluid_properties) for water and water-glycol.

Development tool only: DEWAWI never calls CoolProp at runtime. Install it separately, e.g.
  python3 -m pip install --target /tmp/coolprop CoolProp==8.1.0
  PYTHONPATH=/tmp/coolprop python3 tools/fluid-properties.py --wheel coolprop-8.1.0-....whl > docs/fluid-properties-water-glycol.json

Water: IAPWS-95 (CoolProp HEOS backend). Water-glycol: CoolProp incompressible mixtures MEG and MPG, fits after
Melinder (2010), mass fraction 0 to 0.6. All values at 200 kPa absolute (liquid at 0 degC; pressure influence negligible).
"""
import argparse, hashlib, json, os, sys
from decimal import Decimal

import CoolProp
import CoolProp.CoolProp as CP

PRESSURE_Pa = 200000.0


def decimal(value, digits=6):
    text = format(Decimal(format(value, '.%dg' % digits)), 'f')
    return text.rstrip('0').rstrip('.') if '.' in text else text


def table(name, temperatures, fractions, mixture):
    rows, freezing = [], []
    for x in fractions:
        fluid = name if mixture == 'water' else 'INCOMP::%s[%s]' % (name, x)
        freeze = 0.0 if mixture == 'water' else CP.PropsSI('T_freeze', 'T', 300, 'P', PRESSURE_Pa, fluid) - 273.15
        keys = {'density_kg_m3': 'D', 'specific_heat_J_kg_K': 'C', 'dynamic_viscosity_Pa_s': 'V'}
        valid = [t for t in temperatures if t > freeze]
        values = {t: {key: CP.PropsSI(symbol, 'T', t + 273.15, 'P', PRESSURE_Pa, fluid) for key, symbol in keys.items()} for t in valid}
        # Nodes at or below the freezing temperature only support the interpolation of richer mixtures: they continue the
        # two lowest liquid nodes linearly. A state at or below the interpolated freezing temperature is never returned.
        a, b = valid[0], valid[1]
        for t in temperatures:
            if t not in values: values[t] = {key: values[a][key] + (values[b][key] - values[a][key]) * (t - a) / (b - a) for key in keys}
        rows.append([{key: decimal(values[t][key], 5 if key == 'dynamic_viscosity_Pa_s' else 6) for key in keys} for t in temperatures])
        freezing.append(decimal(round(freeze, 2) + 0.0, 8))
    return rows, freezing


def dataset(key, mixture, name, temperatures, fractions, source, locator, title):
    rows, freezing = table(name, temperatures, fractions, mixture)
    return {'dataset_key': key, 'revision': 1, 'dataset_type': 'fluid_properties', 'schema_version': 1, 'requested_status': 'draft',
            'manufacturer_name': None, 'manufacturer_revision': None, 'data_owner': None, 'source': dict(source, locator=locator),
            'data': {'contract_version': 1, 'usage': 'source_documented', 'missing_evidence': [], 'fluid_key': key, 'mixture': mixture,
                     'concentration_basis': 'mass_fraction', 'volume_reference_degC': None, 'interpolation': 'bilinear_cp_integral_v1',
                     'units': {'temperature': 'degC', 'concentration': 'fraction', 'density': 'kg/m3', 'specific_heat': 'J/(kg K)', 'dynamic_viscosity': 'Pa s', 'specific_enthalpy': 'J/kg'},
                     'temperatures_degC': [decimal(t) for t in temperatures], 'concentrations': [decimal(x) for x in fractions],
                     'properties': rows, 'freezing_degC': freezing}}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--wheel', required=True, help='CoolProp distribution file the values were generated with (hashed as source)')
    args = parser.parse_args()
    with open(args.wheel, 'rb') as handle: sha = hashlib.sha256(handle.read()).hexdigest()
    source = {'source_key': 'coolprop_' + CoolProp.__version__.replace('.', '_'), 'filename': os.path.basename(args.wheel), 'sha256': sha,
              'software': 'CoolProp ' + CoolProp.__version__ + ' (MIT License), generated with tools/fluid-properties.py at 200 kPa',
              'revision': CoolProp.__version__, 'rights_reference': 'CoolProp MIT License; Bell et al. 2014, doi:10.1021/ie4033999'}
    glycol_t = list(range(-35, 45, 5)); fractions = [i / 20 for i in range(13)]
    bundle = {'format': 'dewawi-technical-import', 'format_version': 1, 'template_kind': 'fluid_properties_reference',
              'provenance_note': 'General fluid properties for the hydraulic sizing, independent of any machine. Water: IAPWS-95 (Wagner and Pruss 2002) via CoolProp HEOS. '
              'Water-glycol: CoolProp incompressible mixtures MEG and MPG, fits after Melinder (2010), Properties of Secondary Working Fluids for Indirect Systems, IIF-IIR; '
              'mass fraction of pure glycol without inhibitors, 0 to 0.6. Freezing temperatures are the CoolProp fits of the same sources. Table cells at or below the freezing '
              'temperature of their concentration continue the two lowest liquid nodes of that concentration linearly and only support the interpolation; a state at or below the interpolated freezing '
              'temperature is rejected. Commercial inhibited glycols can differ slightly; use the supplier data sheet for a final design.',
              'datasets': [
                  dataset('fluid_water', 'water', 'Water', list(range(0, 65, 5)), [0], source, "PropsSI('D'|'C'|'V', T, P=200 kPa, 'Water'), IAPWS-95", 'Water'),
                  dataset('fluid_ethylene_glycol_water', 'ethylene_glycol_water', 'MEG', glycol_t, fractions, source, "PropsSI('D'|'C'|'V'|'T_freeze', T, P=200 kPa, 'INCOMP::MEG[x]'), Melinder 2010", 'Ethylene glycol'),
                  dataset('fluid_propylene_glycol_water', 'propylene_glycol_water', 'MPG', glycol_t, fractions, source, "PropsSI('D'|'C'|'V'|'T_freeze', T, P=200 kPa, 'INCOMP::MPG[x]'), Melinder 2010", 'Propylene glycol')]}
    json.dump(bundle, sys.stdout, indent='\t', ensure_ascii=False); sys.stdout.write('\n')


if __name__ == '__main__':
    main()

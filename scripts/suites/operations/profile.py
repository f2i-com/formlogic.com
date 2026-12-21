"""Print a secret-free checklist for one selection. Never read the environment or set live flags."""
import argparse
from pathlib import Path
from qualify import DOC, read, require


def profile(matrix, environment, selection, routes):
    choices = matrix['selections']
    require(selection in choices, 'Use an exact reviewed selection')
    require(len(routes)==len(set(routes)) and set(routes)<=set(choices[selection]['routes']),
            'Only explicit C routes within the selected configuration are available')
    require(environment!='production' or not routes, 'Production begins paused. Use separately reviewed pilot rules.')
    required = set()
    available = {'SUITES_DISCOVERY','SUITES_INSTALL','SUITES_X002_TRIAL'}
    for key, item in matrix['connections'].items():
        available.update(item['flags'])
        if key in routes:
            required.update(item['flags'])
    if environment != 'production':
        required.update(matrix['selectionGates'])
    output = ['# ' + environment + ' / ' + selection + ' / ' + (', '.join(routes) or 'no delivery')]
    output += ['# Catalogue ' + matrix['release']['compiler']['manifest']['catalogue'], '# Pins '+matrix['pins']]
    output += ['SUITES_ROLLOUT=paused']
    if environment != 'production':
        output += ['# Supply an exact owner, business, site and selection pilot rule before installation.']
    for name in sorted(available):
        if name in ('WORKSPACE_CONNECTION_EPOCH','SUITES_HANDOFF_KEY'):
            output.append('# '+name+(' required from the secret store' if name in required else ' unused by this selection'))
        else:
            output.append(name+'='+str(int(name in required)))
    return '\n'.join(output)+'\n'


if __name__ == '__main__':
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument('environment',choices=['development','test','staging','production'])
    cli.add_argument('selection')
    cli.add_argument('routes',nargs='*')
    args=cli.parse_args()
    print(profile(read(DOC/'operational-matrix.json'),args.environment,args.selection,args.routes),end='')

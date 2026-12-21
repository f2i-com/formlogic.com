import { describe, expect, it } from 'vitest';
import { workspaceCandidate } from './workspaceCandidate';
import { workspaceManifests } from './workspaceManifests.generated';
import { workspaceRelease } from './workspaceRelease.generated';

const visible=(data:unknown)=>workspaceCandidate(JSON.stringify(data),'host-instance');
const backend={runtime:'php'};

describe('connection panel visibility',()=>{
  it('recognizes each approved package in both full and public manifest form',()=>{
    for (const [slug,version,schemaVersion,kind,mining] of [...workspaceManifests,...workspaceRelease]) {
      const client={backend,version,[kind]:slug};
      expect(visible(client),slug).toBe(true);
      expect(visible({...client,databases:[{schemaVersion}],backend:{...backend,entry:'backend/index.php'}}),slug).toBe(true);
      expect(visible({...client,databases:[{schemaVersion:schemaVersion+100}]}),slug).toBe(false);
      expect(visible({...client,version:'0.0.0'}),slug).toBe(false);
      expect(visible({...client,workspace:{version:1}}),slug).toBe(mining);
      expect(visible({...client,workspace:{version:2}}),slug).toBe(false);
      if (kind==='slug') {
        expect(visible({...client,id:'formlogic.app.host-instance'}),slug).toBe(true);
        expect(visible({...client,id:'formlogic.app.some-other-install'}),slug).toBe(false);
      }
    }
  });

  it('keeps both equipment versions, the two hire partners and the ticket owners discoverable',()=>{
    for (const [id,version] of [
      ['fl-001-equipment-hire','1.1.0'],['fl-001-equipment-hire','1.1.1'],
      ['fl-002-party-hire-packages','1.0.0'],['fl-033-courier-dispatch-pod','1.0.0'],
      ['fl-211-it-support-retainers','1.0.0'],['fl-218-agency-maintenance-portal','1.0.0'],
      ['fl-248-branch-opening-checklists','1.0.0'],
    ]) expect(visible({id,version,backend}),id).toBe(true);
    expect(visible({slug:'fl-219-meeting-room-av-checks',version:'1.1.0',backend})).toBe(true);
  });

  it('does not mount discovery for standalone projects, nested or malformed manifests',()=>{
    const pack={id:'fl-002-party-hire-packages',backend,version:'1.0.0'};
    for (const raw of [undefined,'','null','{','42','"not an app"',JSON.stringify([pack])]) {
      expect(workspaceCandidate(raw,'host-instance')).toBe(false);
    }
    expect(workspaceCandidate(JSON.stringify(pack),undefined)).toBe(false);
    expect(visible({...pack,id:'fl-002-custom-project'})).toBe(false);
    expect(visible({...pack,id:'another',metadata:pack})).toBe(false);
    expect(visible({...pack,backend:{runtime:'node'}})).toBe(false);
    expect(visible({...pack,backend:{runtime:'php',entry:'custom.php'}})).toBe(false);
  });
});

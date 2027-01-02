import { describe, expect, it } from 'vitest';
import { workspaceCandidate } from './workspaceCandidate';
import { workspaceManifests } from './workspaceManifests.generated';

const visible=(data:unknown)=>workspaceCandidate(JSON.stringify(data),'host-instance');
const backend={runtime:'php'};

describe('connection panel visibility',()=>{
  it('recognizes each approved package in both full and public manifest form',()=>{
    for (const [slug,version,schemaVersion,kind,mining] of workspaceManifests) {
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

  it('keeps the equipment depot, the two hire partners and the ticket owners discoverable, in their one pinned release',()=>{
    const versions=new Map<string,string[]>();
    for (const [slug,version] of workspaceManifests) versions.set(slug,[...versions.get(slug)??[],version]);
    for (const slug of ['fl-001-equipment-hire','fl-002-party-hire-packages','fl-033-courier-dispatch-pod',
      'fl-211-it-support-retainers','fl-218-agency-maintenance-portal','fl-219-meeting-room-av-checks',
      'fl-248-branch-opening-checklists']) expect(versions.get(slug),slug).toHaveLength(1);
  });

  it('lists the two apps whose only connections are opened by the suite release build',()=>{
    for (const code of ['fl-125-','fl-167-']) expect(workspaceManifests.filter(([slug])=>slug.startsWith(code)),code).toHaveLength(1);
  });

  it('does not mount discovery for standalone projects, nested or malformed manifests',()=>{
    const [slug,version]=workspaceManifests.find(([id])=>id.startsWith('fl-002-'))!;
    const pack={id:slug,backend,version};
    expect(visible(pack)).toBe(true);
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

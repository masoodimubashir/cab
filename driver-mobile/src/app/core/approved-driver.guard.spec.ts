import { TestBed } from '@angular/core/testing';
import { Router, UrlTree, provideRouter } from '@angular/router';
import { Observable, firstValueFrom, isObservable, of, throwError } from 'rxjs';
import { ApiService } from './api.service';
import { AuthService } from './auth.service';
import { ApprovedDriverGuard } from './approved-driver.guard';

const KEY = 'dreamcabs_driver_state';

describe('ApprovedDriverGuard', () => {
  let api: jasmine.SpyObj<ApiService>;
  let auth: jasmine.SpyObj<AuthService>;
  let guard: ApprovedDriverGuard;
  let router: Router;

  const run = async () => {
    const r = guard.canActivate();
    return isObservable(r) ? firstValueFrom(r as Observable<boolean | UrlTree>) : r;
  };
  const url = (r: boolean | UrlTree) => (r instanceof UrlTree ? router.serializeUrl(r) : r);
  // A state saved two minutes ago: past the one-minute cache, so the guard asks the server.
  const savedEarlier = (state: string) => localStorage.setItem(KEY, JSON.stringify({ state, at: Date.now() - 120_000 }));

  beforeEach(() => {
    localStorage.removeItem(KEY);
    api = jasmine.createSpyObj<ApiService>('ApiService', ['get']);
    auth = jasmine.createSpyObj<AuthService>('AuthService', ['isLoggedIn', 'logout']);
    auth.isLoggedIn.and.returnValue(true);
    auth.logout.and.resolveTo();
    TestBed.configureTestingModule({
      providers: [provideRouter([]), { provide: ApiService, useValue: api }, { provide: AuthService, useValue: auth }],
    });
    guard = TestBed.inject(ApprovedDriverGuard);
    router = TestBed.inject(Router);
  });

  afterEach(() => localStorage.removeItem(KEY));

  it('sends a carpool driver to the carpool pages when online', async () => {
    api.get.and.returnValue(of({ driver: { driver_type: 'carpool', approval_status: 'approved' }, documents: [] }) as any);
    expect(url(await run())).toBe('/carpool-signup/status');
  });

  it('offline: a driver last seen as carpool still goes to the carpool pages, not the commercial tabs', async () => {
    savedEarlier('carpool');
    api.get.and.returnValue(throwError(() => ({ status: 0 })));
    expect(url(await run())).toBe('/carpool-signup/status');
  });

  it('offline: a commercial driver is let through as before', async () => {
    savedEarlier('approved');
    api.get.and.returnValue(throwError(() => ({ status: 0 })));
    expect(await run()).toBeTrue();
  });

  it('offline with nothing saved: let through as before', async () => {
    api.get.and.returnValue(throwError(() => ({ status: 0 })));
    expect(await run()).toBeTrue();
  });

  it('a signed-out answer (401) still signs out to the welcome page', async () => {
    savedEarlier('carpool');
    api.get.and.returnValue(throwError(() => ({ status: 401 })));
    expect(url(await run())).toBe('/welcome');
    expect(auth.logout).toHaveBeenCalled();
  });
});

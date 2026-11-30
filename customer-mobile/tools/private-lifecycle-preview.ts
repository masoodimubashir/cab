import { Component, NgModule } from '@angular/core';
import { BrowserModule } from '@angular/platform-browser';
import { platformBrowserDynamic } from '@angular/platform-browser-dynamic';
import { RouterModule } from '@angular/router';
import { IonicModule } from '@ionic/angular';
import { of, throwError } from 'rxjs';
import { ApiService } from '../src/app/core/api.service';
import { AuthService } from '../src/app/core/auth.service';
import { RealtimeService } from '../src/app/core/realtime.service';
import { GeolocationService } from '../src/app/core/geolocation.service';
import { PaymentOptionsService } from '../src/app/core/payment-options.service';
import { BookingService } from '../src/app/pages/booking/booking.service';
import { PrivateBookPage } from '../src/app/pages/booking/private/private.page';
import { TripActivePage } from '../src/app/pages/trip-active/trip-active.page';

const stage = new URLSearchParams(location.search).get('stage') || 'search';
const pickup = { lat: 34.3032, lng: 74.4463, address: 'Sopore' };
const drop = { lat: 34.0662, lng: 74.8451, address: 'Srinagar' };
const driver = { id: 7, name: 'Aamir', driver: { vehicle_color: 'White', vehicle_model: 'SUMO' } };
const statuses: Record<string, string> = {
  accepted: 'PAYMENT_PENDING', payment: 'PAYMENT_PENDING', confirmed: 'CONFIRMED',
  approaching: 'EN_ROUTE_PICKUP', code: 'ARRIVED_PICKUP', riding: 'EN_ROUTE_DROP',
  arrived: 'ARRIVED_DROP', paid: 'COMPLETED', cash: 'COMPLETED',
};
const status = statuses[stage];
const prepay = status === 'PAYMENT_PENDING';
const car = stage === 'riding' ? {lat:34.079, lng:74.806} : stage === 'arrived' ? drop : pickup;
const due = prepay ? 1280 : stage === 'cash' ? 1024 : 0;

PrivateBookPage.prototype.ngOnInit = function () {
  Object.assign(this, { step: 'price', waiting: stage === 'offers' ? 'bids' : 'searching',
    locationViewActive: true, pickupCity: {name:'Sopore'}, destinationName:'Srinagar',
    journeyScope:'outstation', vehicleTypes:[{id:1,name:'SUMO'}], vehicleTypeId:1,
    askedAmount:1280, secondsLeft:42, offers:stage === 'offers' ? [
      {id:1, from_role:'driver', amount:1280, driver_name:'Aamir', driver_rating:4.8, eta_minutes:4},
      {id:2, from_role:'driver', amount:1350, driver_name:'Imran', driver_rating:4.7, eta_minutes:6},
    ] : [] });
};
const realTripInit = TripActivePage.prototype.ngOnInit;
TripActivePage.prototype.ngOnInit = function () {
  realTripInit.call(this);
  this.payModalOpen = stage === 'payment';
};

function get(path: string) {
  if (path.includes('/negotiation')) return of({trip: {
    id:79, service_mode:'private', status, driver, payment_method:stage === 'cash' ? 'cash':'razorpay',
    final_fare:1280, pickup_lat:pickup.lat, pickup_lng:pickup.lng, drop_lat:drop.lat, drop_lng:drop.lng,
  }, driver_location:car, payment_due:{amount:due,payable:due > 0, prepay}});
  if (path.endsWith('/start-otp')) return of({start_otp:stage === 'code' ? '4826':null});
  if (path.startsWith('/drivers/nearby')) return of({data:stage === 'offers' ? [
    {id:7,driver_name:'Aamir',lat:34.3035,lng:74.4481},
    {id:8,driver_name:'Imran',lat:34.3042,lng:74.4453},
  ] : []});
  return of({});
}
@Component({ selector:'app-root', standalone:false, template:'<ion-app><ion-router-outlet></ion-router-outlet></ion-app>' })
class PreviewRoot {}
@NgModule({
  imports:[BrowserModule, IonicModule.forRoot(), RouterModule.forRoot([
    {path:'search',loadChildren:()=>import('../src/app/pages/booking/private/private.module').then(m=>m.PrivateBookPageModule)},
    {path:'trip/:tripId',loadChildren:()=>import('../src/app/pages/trip-active/trip-active.module').then(m=>m.TripActivePageModule)},
  ], {useHash:true})], declarations:[PreviewRoot], bootstrap:[PreviewRoot],
  providers:[
    {provide:ApiService,useValue:{get,post:()=>throwError(()=>new Error('Design preview'))}},
    {provide:BookingService,useValue:{trip:{cityId:1,pickup,drop}}},
    {provide:AuthService,useValue:{getUser:()=>null,resolveAvatarUrl:()=>null}},
    {provide:RealtimeService,useValue:{subscribeTracking:()=>()=>{}}},
    {provide:GeolocationService,useValue:{recentPosition:()=>null,getCurrentFix:async()=>null,watchPosition:async()=>null,clearWatch:async()=>{}}},
    {provide:PaymentOptionsService,useValue:{load:async()=>({online:true,gpay:true,cash:true,cash_deposit_percent:20})}},
  ]
})
class PrivatePreviewModule {}
platformBrowserDynamic().bootstrapModule(PrivatePreviewModule).catch(console.error);

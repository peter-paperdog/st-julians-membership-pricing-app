import { Injectable } from '@angular/core';
import { haversineMiles } from '../pricing/membership-pricing';

@Injectable({
  providedIn: 'root'
})
export class DistanceService {
  /** Distance in miles (see pricing/membership-pricing.ts). */
  haversineDistance(lat1: number, lon1: number, lat2: number, lon2: number): number {
    return haversineMiles(lat1, lon1, lat2, lon2);
  }
}

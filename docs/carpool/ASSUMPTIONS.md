# Carpool assumptions and open questions

Defaults the code follows that the client has not confirmed. If the client answers differently, change the code and move the line to `DECISIONS.md`.

## Defaults in use
| # | Default |
|---|---|
| A1 | Requests stay open until the carpool is completed or cancelled; a driver may accept riders after departure. |
| A7, A8 | A rider can leave after being accepted, and a driver can remove a rider; the seat reopens and the other side is told. |
| A12 | One driver may have overlapping carpools. |
| A13 | No-show has no penalty. |
| A15 | A carpool with no riders doesn't count as a ride. |
| A16 | Carpools removed when a plan ends don't come back when the driver renews. |
| A17 | A plan ending during a ride doesn't affect that ride. |
| A25, A26 | Carpool trips share the rider's My trips list (Carpool badge); riders reach carpool Messages from there. |
| A30, A31 | Blocking a driver cancels their upcoming carpools; banning a rider removes them from upcoming carpools. Carpools on the road are never touched. |
| A32 | An admin-cancelled carpool shows "Cancelled by Dream Cabs". |
| A35 | Insurance expiry: reminders and the publish block; no automatic account block. |
| A36 | "Carpool enabled" off stops new carpools and requests and hides the tile; running carpools, chats and jobs continue. |
| A37 | A driver who picked the wrong type is deleted by an admin and signs up again. |
| A38 | Driver sign-up stays open while carpool is switched off (only the kill switch closes it). |
| A39 | A carpool may depart at most one day after the driver's plan (or the waiting plan) ends. |

## Open questions
1. **Legal review before launch:**
   - Can a price per seat be shown at all (Q26)?
   - Do private cars carrying passengers need anything beyond "payments are between users"?
   - Get the client's lawyer to answer both.
2. **Receipt for plan purchases:** should it show GST? This blocks the plan receipt and the admin Payments tab.
3. **Refund of a plan from the Razorpay dashboard:** should it end the plan? Today it doesn't (the wallet top-up doesn't either).
4. **Privacy policy:** a sentence about the carpool driver's location being shared with riders during a ride is drafted. It needs approval, then goes on the `/privacy` page.
5. **Should no-show need a minimum wait without live location?** Today it is "any time" when the driver shares no location.

/** A registered player as `/players/find` and `/players/public/find` answer (App\Http\Response\FoundPlayer). */
export interface UserSearchData {
	nickname: string;
	code: string;
	rank: number;
	birthdayToday: boolean | null;
}

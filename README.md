# wp_listed_company
A WordPress plugin for managing and searching a directory of companies listed on NSE and BSE.
Features
Frontend company search with "load more"
A–Z and 0–9 company browser
Admin screen to add, edit, delete and search companies (100 per page)
Bulk add and update by CSV
Optional Redis caching of search results for 1 hour
# Requirements
WordPress with MySQL or MariaDB
PHP with the mysqli extension
Optional: the PHP Redis extension and a Redis server at 127.0.0.1:6379

Shortcodes      =>      Shortcode	Output

[company_search]	=> Search box with results
[listed_company_by_alpahabet]	=> Browse companies by first letter or digit


# CSV import
The first row must contain column names. company_name and isin are required.

Column	                             Notes
company_name	(Required)
isin	(Required)       =>              Used to match existing companies
symbol	(Optional)
nse_symbol	(Optional)
bse_code	(Optional)
exchange	             =>              NSE, BSE or BOTH.
company_url	           =>              Full URL starting with http:// or https://

# IOF-XML File Manipulation Tools

## 1. Entry Registration File Generator
A tool designed to generate input files for registering entries in MeOS (and potentially other orienteering software). It takes multiple files as input, allowing you to select a base file and map its fields to other files based on priority.

### Example workflow:
1. **Import 3 files:**
   - `Base.csv` (containing Last Name, First Name, Course, and Gender)
   - Federal Database (XML)
   - Rental Chips List (CSV with Last Name and First Name)
2. **Map the fields:** Link `Base.csv` to the XML database and the rental chips CSV using *Last Name* and *First Name*.
3. **Generate the output:** Create a new IOF-XML file containing everyone from `Base.csv`, automatically populated with their chip number from the federal database—or falling back to the rental CSV if not found. You can also automatically generate categories by concatenating the course name from `Base.csv` and the gender from the federal database.

---

*Other tools to come...*
